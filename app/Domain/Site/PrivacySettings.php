<?php
declare(strict_types=1);

namespace Kalyx\Domain\Site;

use Kalyx\Domain\Page\PageRepository;

defined('KALYX_ENTRY') || exit;

/**
 * Lectura de los ajustes de privacidad (ADR-0033): dónde está la política y si hay que mostrar
 * el aviso. Sin dependencias de escritura, para que el sitio público y los widgets la usen sin
 * ciclos (la creación y el guardado están en PrivacyService).
 */
final class PrivacySettings
{
    public const KEY = 'site.privacy';
    public const DEFAULT_BANNER = /* @t */ 'Este sitio no usa cookies de analítica ni de publicidad. Algunos contenidos, como vídeos y mapas, son de otros servicios que pueden usar sus propias cookies: se cargan solo si lo aceptas.';

    public function __construct(
        private readonly SiteSettings $settings,
        private readonly PageRepository $pages,
    ) {
    }

    /** @return array{page_id: int|null, banner: bool, banner_text: string} */
    public function get(): array
    {
        $raw = $this->settings->get(self::KEY, []);
        $raw = is_array($raw) ? $raw : [];
        return [
            'page_id' => isset($raw['page_id']) && is_int($raw['page_id']) ? $raw['page_id'] : null,
            'banner' => (bool) ($raw['banner'] ?? false),
            // Vacío o igual al texto estándar (instalaciones anteriores lo guardaban): el estándar, traducido.
            'banner_text' => is_string($raw['banner_text'] ?? null) && $raw['banner_text'] !== '' && $raw['banner_text'] !== self::DEFAULT_BANNER
                ? $raw['banner_text'] : t(self::DEFAULT_BANNER),
        ];
    }

    /** @return array<string, mixed>|null la página de la política (si sigue existiendo) */
    public function page(): ?array
    {
        $id = $this->get()['page_id'];
        return $id !== null ? $this->pages->findById($id) : null;
    }

    /**
     * Ruta pública de la política publicada ('/politica-de-privacidad') o null. Con un idioma
     * adicional (ADR-0043), la de su traducción publicada ('/en/privacy-policy'); si no la
     * tiene, la del idioma principal.
     */
    public function policyPath(string $locale = ''): ?string
    {
        $page = $this->page();
        if ($page === null) {
            return null;
        }
        if ($locale !== '') {
            $version = $this->pages->translations($page['translation_of'] ?? $page['id'])[$locale] ?? null;
            if ($version !== null && $version['published']) {
                return '/' . strtolower($locale) . '/' . $version['slug'];
            }
        }
        if ((string) ($page['locale'] ?? '') !== '') {
            // La política elegida está en otro idioma: se busca la versión del principal.
            $main = $this->pages->translations($page['translation_of'] ?? $page['id'])[''] ?? null;
            return $main !== null && $main['published'] ? '/' . $main['slug'] : null;
        }
        return $page['status'] === 'published' ? '/' . $page['slug'] : null;
    }

    /** @return array{text: string, policy: string}|null aviso para el sitio: activado y con la política publicada */
    public function banner(string $locale = ''): ?array
    {
        $s = $this->get();
        $path = $s['banner'] ? $this->policyPath($locale) : null;
        // En un idioma adicional, el texto personalizado (escrito en el principal) no sirve:
        // se usa el estándar traducido.
        $text = $locale === '' ? $s['banner_text'] : t(self::DEFAULT_BANNER);
        return $path === null ? null : ['text' => $text, 'policy' => $path];
    }
}
