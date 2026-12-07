<?php
declare(strict_types=1);

namespace Kalyx\Site;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Modules\ModuleRegistry;
use Kalyx\Domain\Layout\LayoutValidator;
use Kalyx\Domain\Post\PostKind;
use Kalyx\Domain\Post\PostQuery;
use Kalyx\Domain\Post\PostService;
use Kalyx\Domain\Site\PublicRoutes;
use Kalyx\Domain\Site\SiteLanguages;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * /sitemap.xml y /robots.txt (v5, V5-c, B5). El sitemap lista lo que un buscador puede indexar:
 * páginas publicadas sin noindex ni acceso reservado (C12) y, con sus módulos activos, el archivo,
 * las categorías con algo publicado y cada entrada o noticia visible. Las traducciones van juntas con
 * xhtml:link hreflang. Instalado en una subcarpeta, robots.txt solo cuenta si el sitio está en la
 * raíz del dominio: el sitemap se puede enviar igualmente a los buscadores.
 */
final class SitemapController
{
    /** Tope de URL por sitemap (el estándar admite 50 000). */
    private const MAX_URLS = 10000;

    public function __construct(
        private readonly Connection $db,
        private readonly SiteView $view,
        private readonly SiteSettings $settings,
        private readonly SiteLanguages $languages,
        private readonly PublicRoutes $routes,
        private readonly ModuleRegistry $modules,
        private readonly PostQuery $posts,
    ) {
    }

    public function robots(Request $request): Response
    {
        $bp = $request->basePath();
        $body = "User-agent: *\n"
            . 'Disallow: ' . $bp . "/admin/\n"
            . 'Disallow: ' . $bp . "/install\n"
            . 'Disallow: ' . $bp . "/api/\n"
            . 'Disallow: ' . $bp . "/assistant/\n"
            . "\nSitemap: " . $this->view->baseUrl($request) . "/sitemap.xml\n";
        return (new Response($body, 200, ['Content-Type' => 'text/plain; charset=utf-8']))->withHeader('Cache-Control', 'no-cache');
    }

    public function sitemap(Request $request): Response
    {
        $base = $this->view->baseUrl($request);
        $x = static fn (string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";
        $count = 0;
        foreach ($this->groups() as $group) {
            foreach ($group as $entry) {
                if (++$count > self::MAX_URLS) {
                    break 2;
                }
                $xml .= '<url><loc>' . $x($base . $entry['path']) . '</loc>';
                if ($entry['lastmod'] !== null) {
                    $xml .= '<lastmod>' . gmdate('Y-m-d', $entry['lastmod']) . '</lastmod>';
                }
                if (count($group) > 1) {
                    foreach ($group as $alt) {
                        $xml .= '<xhtml:link rel="alternate" hreflang="' . $x($this->languages->languageOf($alt['locale'])) . '" href="' . $x($base . $alt['path']) . '"/>';
                    }
                }
                $xml .= "</url>\n";
            }
        }
        $xml .= "</urlset>\n";
        return (new Response($xml, 200, ['Content-Type' => 'application/xml; charset=utf-8']))->withHeader('Cache-Control', 'no-cache');
    }

    /**
     * Las URL indexables, agrupadas por traducciones.
     *
     * @return list<list<array{locale: string, path: string, lastmod: int|null}>>
     */
    public function groups(): array
    {
        $active = $this->languages->all();
        $groups = [];
        $home = $this->settings->homePageId();
        $homeGroup = null;
        if ($home !== null) {
            $row = $this->db->selectOne('SELECT id, translation_of FROM pages WHERE id = ?', [$home]);
            $homeGroup = $row === null ? null : (int) ($row['translation_of'] ?? $row['id']);
        }
        $rows = $this->db->select("SELECT id, slug, locale, translation_of, meta_seo, layout_structure, published_at, updated_at FROM pages
            WHERE status = 'published' AND published_revision_id IS NOT NULL ORDER BY id");
        foreach ($rows as $row) {
            $locale = (string) $row['locale'];
            if (!array_key_exists($locale, $active)) {
                continue;
            }
            $seo = is_string($row['meta_seo']) ? json_decode($row['meta_seo'], true) : $row['meta_seo'];
            if (is_array($seo) && ($seo['noindex'] ?? false) === true) {
                continue;
            }
            try {
                $structure = LayoutValidator::decode(is_string($row['layout_structure']) ? $row['layout_structure'] : (string) json_encode($row['layout_structure']));
            } catch (\Throwable) {
                continue;
            }
            if (isset($structure['settings']['access'])) {
                continue; // página reservada (C12)
            }
            $group = (int) ($row['translation_of'] ?? $row['id']);
            $groups['page:' . $group][] = ['locale' => $locale, 'path' => $this->languages->path($locale, $group === $homeGroup ? null : (string) $row['slug']),
                'lastmod' => PostService::unix($row['updated_at'] ?? $row['published_at'])];
        }
        if (!isset($groups['page:' . $homeGroup])) {
            // Sin portada publicada, la raíz muestra la bienvenida: también cuenta.
            $groups = ['home' => [['locale' => '', 'path' => '/', 'lastmod' => null]]] + $groups;
        }

        foreach ([PostKind::POST, PostKind::NEWS] as $kind) {
            $module = PostKind::module($kind);
            if (!$this->modules->isActive($module)) {
                continue;
            }
            foreach (array_keys($active) as $locale) {
                $groups['archive:' . $kind][] = ['locale' => (string) $locale, 'path' => $this->routes->path($module, (string) $locale), 'lastmod' => null];
            }
            foreach ($this->posts->usedCategories($kind) as $c) {
                if (array_key_exists($c['locale'], $active)) {
                    $groups['category:' . $kind . ':' . $c['locale'] . ':' . $c['slug']][] = ['locale' => $c['locale'],
                        'path' => $this->routes->path($module, $c['locale'], 'category', $c['slug']), 'lastmod' => null];
                }
            }
        }
        $kinds = array_values(array_filter([PostKind::POST, PostKind::NEWS], fn (string $k): bool => $this->modules->isActive(PostKind::module($k))));
        foreach ($this->posts->everything($kinds, self::MAX_URLS) as $post) {
            if (!array_key_exists($post['locale'], $active) || ($post['meta_seo']['noindex'] ?? false) === true) {
                continue;
            }
            $groups['post:' . ($post['translation_of'] ?? $post['id'])][] = ['locale' => $post['locale'],
                'path' => $this->routes->path(PostKind::module($post['kind']), $post['locale'], $post['slug']),
                'lastmod' => PostService::unix($post['updated_at'] ?? $post['published_at'])];
        }
        return array_values($groups);
    }
}
