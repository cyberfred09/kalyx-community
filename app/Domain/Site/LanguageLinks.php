<?php
declare(strict_types=1);

namespace Kalyx\Domain\Site;

use Kalyx\Domain\Page\PageRepository;

defined('KALYX_ENTRY') || exit;

/**
 * Enlaces del selector de idioma (ADR-0043, M6): para la página que se está viendo, la URL de
 * su versión en cada idioma del sitio.
 *
 * - Si la página tiene traducción publicada en un idioma, enlaza a ella.
 * - Si no, a la portada de ese idioma (si está publicada) o, con $fallback = 'hide', nada.
 * - La portada de cada idioma es la traducción de la página de inicio (/, /en).
 */
final class LanguageLinks
{
    public function __construct(
        private readonly SiteLanguages $languages,
        private readonly PageRepository $pages,
        private readonly SiteSettings $settings,
    ) {
    }

    /**
     * @param int|null $pageId página que se pinta (null: 404 o portada provisional)
     * @param string $locale idioma de esa página (pages.locale)
     * @param string $fallback home | hide: qué hacer con un idioma sin traducción
     * @return list<array{locale: string, code: string, name: string, path: string|null, current: bool}>
     *         path null = ese idioma no tiene nada publicado que enlazar
     */
    public function forPage(?int $pageId, string $locale, string $fallback = 'home'): array
    {
        if (!$this->languages->isMultilingual()) {
            return [];
        }
        $versions = [];
        if ($pageId !== null) {
            $page = $this->pages->findById($pageId);
            if ($page !== null) {
                $versions = $this->pages->translations($page['translation_of'] ?? $page['id']);
            }
        }
        $homes = $this->homes();
        $homeGroup = $homes['group'];
        $out = [];
        foreach ($this->languages->all() as $pageLocale => $code) {
            $pageLocale = (string) $pageLocale;
            $version = $versions[$pageLocale] ?? null;
            $path = null;
            if ($version !== null && $version['published']) {
                $isHome = $homeGroup !== null && $version['id'] === ($homes['ids'][$pageLocale] ?? null);
                $path = $this->languages->path($pageLocale, $isHome ? null : $version['slug']);
            } elseif ($fallback === 'home' && isset($homes['ids'][$pageLocale])) {
                $path = $this->languages->path($pageLocale, null);
            }
            $current = $pageLocale === $locale;
            if ($path === null && !$current && $fallback === 'hide') {
                continue;
            }
            $out[] = ['locale' => $pageLocale, 'code' => $code, 'name' => $this->languages->name($pageLocale), 'path' => $path, 'current' => $current];
        }
        return $out;
    }

    /** @return array{group: int|null, ids: array<string, int>} portada publicada de cada idioma */
    private function homes(): array
    {
        $homeId = $this->settings->homePageId();
        $home = $homeId === null ? null : $this->pages->findById($homeId);
        if ($home === null) {
            return ['group' => null, 'ids' => []];
        }
        $group = $home['translation_of'] ?? $home['id'];
        $ids = [];
        foreach ($this->pages->translations($group) as $locale => $version) {
            if ($version['published']) {
                $ids[(string) $locale] = $version['id'];
            }
        }
        return ['group' => $group, 'ids' => $ids];
    }
}
