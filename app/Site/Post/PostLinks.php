<?php
declare(strict_types=1);

namespace Kalyx\Site\Post;

use Kalyx\Core\Modules\ModuleRegistry;
use Kalyx\Domain\Post\PostKind;
use Kalyx\Domain\Post\PostQuery;
use Kalyx\Domain\Post\PostTaxonomy;
use Kalyx\Domain\Site\SiteLanguages;

defined('KALYX_ENTRY') || exit;

/**
 * Enlaces a las entradas y noticias para Diseño → Menús (v5, V5-b, B4): el archivo, cada categoría y
 * las últimas publicadas de los módulos activos, en cada idioma. El gestor los ofrece como sugerencias
 * de un enlace (una ruta del sitio, que sigue valiendo aunque cambie el título).
 */
final class PostLinks
{
    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly PostQuery $query,
        private readonly PostTaxonomy $taxonomy,
        private readonly PostCards $cards,
        private readonly SiteLanguages $languages,
    ) {
    }

    /** @return list<array{url: string, label: string}> */
    public function suggestions(int $recent = 20): array
    {
        $out = [];
        $multi = $this->languages->isMultilingual();
        foreach (PostKind::ALL as $kind) {
            if (!$this->modules->isActive(PostKind::module($kind))) {
                continue;
            }
            $label = PostKind::publicLabel($kind);
            foreach ($this->languages->all() as $locale => $code) {
                $locale = (string) $locale;
                $lang = $multi ? ' · ' . strtoupper((string) $code) : '';
                $out[] = ['url' => rtrim($this->cards->path($kind, $locale, ''), '/'), 'label' => $label . $lang];
                foreach ($this->taxonomy->categories($kind, $locale) as $c) {
                    $out[] = ['url' => $this->cards->categoryPath($kind, $locale, $c['slug']), 'label' => $label . ' · ' . $c['name'] . $lang];
                }
            }
            foreach ($this->query->recent($kind, $recent) as $p) {
                $out[] = ['url' => $this->cards->path($kind, $p['locale'], $p['slug']), 'label' => $p['title'] . ($multi ? ' · ' . strtoupper($this->languages->languageOf($p['locale'])) : '')];
            }
        }
        return $out;
    }
}
