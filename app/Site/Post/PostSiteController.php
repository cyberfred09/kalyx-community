<?php
declare(strict_types=1);

namespace Kalyx\Site\Post;

use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\I18n\Translator;
use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\MediaProvider;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Layout\Widget\MediaPicture;
use Kalyx\Domain\Page\PageRepository;
use Kalyx\Domain\Post\PostKind;
use Kalyx\Domain\Post\PostLayout;
use Kalyx\Domain\Post\PostQuery;
use Kalyx\Domain\Post\PostService;
use Kalyx\Domain\Post\PostSettings;
use Kalyx\Domain\Post\PostTaxonomy;
use Kalyx\Domain\Site\PublicRoutes;
use Kalyx\Domain\Site\SiteIdentity;
use Kalyx\Domain\Site\SiteLanguages;
use Kalyx\Domain\Site\SiteProfile;
use Kalyx\Site\SiteController;
use Kalyx\Site\SiteView;

defined('KALYX_ENTRY') || exit;

/**
 * Lado público de las entradas y noticias (v5, V5-b, B4): archivo con paginación (o la página del
 * sitio elegida para la primera), categorías, etiquetas y la publicación con la cabecera y el pie del
 * sitio, migas, fecha, autor, tiempo de lectura, etiquetas y relacionadas. Un controlador para los dos
 * módulos: cada uno lo extiende con su tipo. V5-c: RSS del módulo y de cada categoría, Open Graph y
 * datos estructurados BlogPosting / NewsArticle.
 */
abstract class PostSiteController
{
    public function __construct(
        protected readonly PostQuery $query,
        protected readonly PostCards $cards,
        protected readonly PostSettings $settings,
        protected readonly PostTaxonomy $taxonomy,
        protected readonly SiteView $view,
        protected readonly SiteController $site,
        protected readonly PublicRoutes $routes,
        protected readonly SiteLanguages $languages,
        protected readonly SiteIdentity $identity,
        protected readonly PageRepository $pages,
        protected readonly MediaProvider $media,
        protected readonly SiteProfile $profile,
    ) {
    }

    /** 'post' o 'news' */
    abstract protected function kind(): string;

    public function archive(Request $request): Response
    {
        $locale = $this->begin($request);
        $kind = $this->kind();
        $config = $this->settings->get($kind);
        $page = $this->pageNumber($request);
        $path = $this->routes->path(PostKind::module($kind), $locale);
        // Archivo propio: una página del sitio (o su traducción) para la primera página.
        if ($page === 1 && ($custom = $this->customArchive($config['archive_page'], $locale)) !== null) {
            $seo = is_array($custom['meta_seo'] ?? null) ? $custom['meta_seo'] : [];
            return $this->view->page($request, $custom['structure'], [
                'title' => (string) ($seo['title'] ?? $custom['title']),
                'description' => (string) ($seo['description'] ?? ''),
                'noindex' => ($seo['noindex'] ?? false) === true,
                'canonical' => $this->view->canonical($path),
                'page_id' => $custom['id'],
                'locale' => $locale,
                'feeds' => $this->feeds($request, $locale),
            ]);
        }
        $title = PostKind::publicLabel($kind);
        $html = $this->categoryNav($request, $locale);
        $html .= $this->list($request, $locale, [], $page, $config, $kind === PostKind::NEWS ? t('Todavía no hay noticias.') : t('Todavía no hay entradas.'));
        return $this->view->system($request, $title, $html, $this->meta($locale, $path, $page, '') + ['feeds' => $this->feeds($request, $locale)], 200, [],
            [[t('Inicio'), $this->languages->path($locale, null)], [$title, null]]);
    }

    public function category(Request $request): Response
    {
        $locale = $this->begin($request);
        $kind = $this->kind();
        $cat = $this->query->category($kind, $locale, (string) $request->attribute('slug', ''));
        if ($cat === null) {
            return $this->site->notFound($request, $locale);
        }
        $config = $this->settings->get($kind);
        $page = $this->pageNumber($request);
        $html = $cat['description'] !== '' ? '<p class="k-posts-intro">' . Escaper::html($cat['description']) . '</p>' : '';
        $html .= $this->categoryNav($request, $locale, $cat['id']);
        $html .= $this->list($request, $locale, ['category' => $cat['id']], $page, $config, t('No hay publicaciones en esta categoría.'));
        $label = PostKind::publicLabel($kind);
        return $this->view->system($request, $cat['name'], $html,
            $this->meta($locale, $this->routes->path(PostKind::module($kind), $locale, 'category', $cat['slug']), $page, $cat['description'])
                + ['feeds' => $this->feeds($request, $locale, $cat)], 200, [],
            [[t('Inicio'), $this->languages->path($locale, null)], [$label, $this->routes->path(PostKind::module($kind), $locale)], [$cat['name'], null]]);
    }

    public function tag(Request $request): Response
    {
        $locale = $this->begin($request);
        $kind = $this->kind();
        $tag = $this->query->tag($kind, $locale, (string) $request->attribute('slug', ''));
        if ($tag === null) {
            return $this->site->notFound($request, $locale);
        }
        $config = $this->settings->get($kind);
        $page = $this->pageNumber($request);
        $title = t('Etiqueta: {etiqueta}', ['etiqueta' => $tag['name']]);
        $html = $this->list($request, $locale, ['tag' => $tag['id']], $page, $config, t('No hay publicaciones con esta etiqueta.'));
        $meta = $this->meta($locale, $this->routes->path(PostKind::module($kind), $locale, 'tag', $tag['slug']), $page, '');
        // Las etiquetas son muchas y finas: no van a los buscadores (contenido casi duplicado).
        $meta['index'] = false;
        return $this->view->system($request, $title, $html, $meta + ['public' => true], 200, [],
            [[t('Inicio'), $this->languages->path($locale, null)], [PostKind::publicLabel($kind), $this->routes->path(PostKind::module($kind), $locale)], [$tag['name'], null]]);
    }

    public function show(Request $request): Response
    {
        $locale = $this->begin($request);
        $kind = $this->kind();
        $post = $this->query->bySlug($kind, $locale, (string) $request->attribute('slug', ''));
        if ($post === null) {
            return $this->site->notFound($request, $locale);
        }
        $module = PostKind::module($kind);
        $context = (new RenderContext($request->basePath()))->forPage(null, $request->path(), $locale);
        $slots = ['before' => SiteView::slot(), 'meta' => SiteView::slot(), 'after' => SiteView::slot()];

        // Migas: Inicio › Blog › (primera categoría) › título.
        $crumbs = [[t('Inicio'), $this->languages->path($locale, null)], [PostKind::publicLabel($kind), $this->routes->path($module, $locale)]];
        if ($post['categories'] !== []) {
            $crumbs[] = [$post['categories'][0]['name'], $this->cards->categoryPath($kind, $locale, $post['categories'][0]['slug'])];
        }
        $crumbs[] = [$post['title'], null];

        // Fecha · autor · lectura, categorías y portada.
        $by = [PostCards::time($post['published_at'])];
        if ($post['author'] !== '') {
            $by[] = '<span class="k-post-author">' . Escaper::html(t('Por {autor}', ['autor' => $post['author']])) . '</span>';
        }
        $by[] = '<span>' . Escaper::html(t('{n, plural, one {1 minuto de lectura} other {{n} minutos de lectura}}', ['n' => PostCards::readingMinutes($post['body'])])) . '</span>';
        $meta = '<p class="k-post-byline">' . implode(' · ', array_filter($by)) . '</p>';
        if ($post['categories'] !== []) {
            $meta .= '<p class="k-post-meta">' . implode(' ', array_map(fn (array $c): string => '<a class="k-post-cat" href="'
                . Escaper::attr($request->url($this->cards->categoryPath($kind, $locale, $c['slug']))) . '">' . Escaper::html($c['name']) . '</a>', $post['categories'])) . '</p>';
        }
        $cover = $post['cover_media_id'] !== null ? ($this->media->views([$post['cover_media_id']])[$post['cover_media_id']] ?? null) : null;
        $image = $cover === null ? '' : MediaPicture::largestUrl($cover, new RenderContext(''));
        $image = $image === '' ? null : $this->view->baseUrl($request) . $image;
        if ($cover !== null) {
            $meta .= '<figure class="k-post-hero">' . MediaPicture::img($cover, (string) ($cover['alt'] ?? ''), $context, '(max-width: 860px) 100vw, 820px', false, 'k-post-img') . '</figure>';
        }

        // Etiquetas y relacionadas.
        $after = '';
        if ($post['tags'] !== []) {
            $after .= '<p class="k-post-tags"><span class="k-sr">' . Escaper::html(t('Etiquetas:')) . ' </span>' . implode(' ', array_map(fn (array $t): string => '<a class="k-post-tag" rel="tag" href="'
                . Escaper::attr($request->url($this->routes->path($module, $locale, 'tag', $t['slug']))) . '">#' . Escaper::html($t['name']) . '</a>', $post['tags'])) . '</p>';
        }
        $related = $this->query->related($post, 3);
        if ($related !== []) {
            $after .= '<section class="k-post-related" aria-labelledby="k-related-h"><h2 id="k-related-h">' . Escaper::html(t('También te puede interesar')) . '</h2>'
                . $this->cards->html($related, $context, 'grid', 3, ['excerpt' => false], 3) . '</section>';
        }

        $structure = PostLayout::page($post, $post['body'], array_map(SiteView::slotWidget(...), $slots));
        $seo = $post['meta_seo'];
        $path = $this->routes->path($module, $locale, $post['slug']);
        $description = (string) ($seo['description'] ?? '') !== '' ? (string) $seo['description'] : $post['excerpt'];
        $published = self::iso($post['published_at']);
        $modified = self::iso($post['updated_at']) ?? $published;
        return $this->view->withSlots($request, $structure, [
            'title' => (string) ($seo['title'] ?? '') !== '' ? (string) $seo['title'] : $post['title'],
            'description' => $description,
            'noindex' => ($seo['noindex'] ?? false) === true,
            'canonical' => $this->view->canonical($path),
            'alternates' => $this->alternates($post),
            'locale' => $locale,
            'og' => ['type' => 'article', 'image' => $image, 'published_time' => $published, 'modified_time' => $modified],
            'json_ld' => [$this->articleJsonLd($request, $post, $path, $description, $image, $published, $modified)],
            'feeds' => $this->feeds($request, $locale),
        ], [$slots['before'] => $this->crumbs($request, $crumbs), $slots['meta'] => $meta, $slots['after'] => $after]);
    }

    /** RSS del módulo (/blog/feed, /en/blog/feed): las 20 más recientes del idioma. */
    public function feed(Request $request): Response
    {
        return $this->rss($request, $this->begin($request), null);
    }

    /** RSS de una categoría (/blog/categoria/huerto/feed). */
    public function categoryFeed(Request $request): Response
    {
        $locale = $this->begin($request);
        $cat = $this->query->category($this->kind(), $locale, (string) $request->attribute('slug', ''));
        return $cat === null ? $this->site->notFound($request, $locale) : $this->rss($request, $locale, $cat);
    }

    // ------------------------------------------------------------ Apoyo

    /** @param array{id: int, name: string, slug: string, description: string}|null $cat */
    private function rss(Request $request, string $locale, ?array $cat): Response
    {
        $kind = $this->kind();
        $module = PostKind::module($kind);
        $base = $this->view->baseUrl($request);
        $x = static fn (string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $rows = $this->query->feed($kind, $locale, $cat['id'] ?? 0, 20);
        $title = $this->profile->name() . ' · ' . PostKind::publicLabel($kind) . ($cat !== null ? ' · ' . $cat['name'] : '');
        $link = $base . ($cat !== null ? $this->routes->path($module, $locale, 'category', $cat['slug']) : $this->routes->path($module, $locale));
        $self = $base . $this->feedPath($locale, $cat);
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom"><channel>'
            . '<title>' . $x($title) . '</title><link>' . $x($link) . '</link>'
            . '<description>' . $x($cat !== null && $cat['description'] !== '' ? $cat['description'] : $title) . '</description>'
            . '<language>' . $x($this->languages->languageOf($locale)) . '</language>'
            . '<atom:link href="' . $x($self) . '" rel="self" type="application/rss+xml"/>';
        if ($rows !== [] && ($u = PostService::unix($rows[0]['published_at'])) !== null) {
            $xml .= '<lastBuildDate>' . gmdate(DATE_RSS, $u) . '</lastBuildDate>';
        }
        foreach ($rows as $row) {
            $url = $base . $this->cards->path($kind, $locale, $row['slug']);
            $xml .= '<item><title>' . $x($row['title']) . '</title><link>' . $x($url) . '</link><guid isPermaLink="true">' . $x($url) . '</guid>';
            if (($u = PostService::unix($row['published_at'])) !== null) {
                $xml .= '<pubDate>' . gmdate(DATE_RSS, $u) . '</pubDate>';
            }
            if ($row['excerpt'] !== '') {
                $xml .= '<description>' . $x($row['excerpt']) . '</description>';
            }
            foreach ($row['categories'] as $c) {
                $xml .= '<category>' . $x($c['name']) . '</category>';
            }
            $xml .= '</item>';
        }
        $xml .= '</channel></rss>' . "\n";
        return (new Response($xml, 200, ['Content-Type' => 'application/rss+xml; charset=utf-8']))->withHeader('Cache-Control', 'no-cache');
    }

    private function feedPath(string $locale, ?array $cat): string
    {
        $module = PostKind::module($this->kind());
        return ($cat !== null ? $this->routes->path($module, $locale, 'category', $cat['slug']) : $this->routes->path($module, $locale)) . '/' . PostService::FEED_SLUG;
    }

    /**
     * Enlaces RSS del <head>: el del módulo y, en una categoría, el suyo.
     *
     * @param array{id: int, name: string, slug: string, description: string}|null $cat
     * @return list<array{0: string, 1: string}>
     */
    private function feeds(Request $request, string $locale, ?array $cat = null): array
    {
        $base = $this->view->baseUrl($request);
        $label = $this->profile->name() . ' · ' . PostKind::publicLabel($this->kind());
        $out = [[$label, $base . $this->feedPath($locale, null)]];
        if ($cat !== null) {
            $out[] = [$label . ' · ' . $cat['name'], $base . $this->feedPath($locale, $cat)];
        }
        return $out;
    }

    /**
     * BlogPosting (entradas) o NewsArticle (noticias), ya codificado para <script>.
     *
     * @param array<string, mixed> $post de PostQuery::bySlug()
     */
    private function articleJsonLd(Request $request, array $post, string $path, string $description, ?string $image, ?string $published, ?string $modified): string
    {
        $base = $this->view->baseUrl($request);
        $data = ['@context' => 'https://schema.org', '@type' => $this->kind() === PostKind::NEWS ? 'NewsArticle' : 'BlogPosting',
            'headline' => mb_substr((string) $post['title'], 0, 110), 'mainEntityOfPage' => $base . $path, 'url' => $base . $path,
            'inLanguage' => $this->languages->languageOf((string) $post['locale'])];
        if ($description !== '') {
            $data['description'] = $description;
        }
        if ($image !== null) {
            $data['image'] = [$image];
        }
        if ($published !== null) {
            $data['datePublished'] = $published;
        }
        if ($modified !== null) {
            $data['dateModified'] = $modified;
        }
        if ($post['author'] !== '') {
            $data['author'] = ['@type' => 'Person', 'name' => $post['author']];
        }
        $data['publisher'] = ['@type' => 'Organization', 'name' => $this->profile->name(), 'url' => $base . '/'];
        if ($post['categories'] !== []) {
            $data['articleSection'] = $post['categories'][0]['name'];
        }
        if ($post['tags'] !== []) {
            $data['keywords'] = implode(', ', array_column($post['tags'], 'name'));
        }
        return (string) json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function iso(mixed $value): ?string
    {
        $u = PostService::unix($value);
        return $u === null ? null : gmdate('Y-m-d\TH:i:s\Z', $u);
    }

    /**
     * Listado paginado con las fijadas en su sitio.
     *
     * @param array{category?: int, tag?: int} $filter
     * @param array{archive_page: int, per_page: int, layout: string} $config
     */
    private function list(Request $request, string $locale, array $filter, int $page, array $config, string $empty): string
    {
        $context = (new RenderContext($request->basePath()))->forPage(null, $request->path(), $locale);
        $list = $this->query->listing([$this->kind()], $locale, $filter, $config['per_page'], ($page - 1) * $config['per_page']);
        if ($list['rows'] === []) {
            return '<p class="k-posts-empty">' . Escaper::html($empty) . '</p>';
        }
        return $this->cards->html($list['rows'], $context, $config['layout'], 3, ['author' => true]) . $this->pager($request, $page, $list['total'], $config['per_page']);
    }

    private function categoryNav(Request $request, string $locale, int $current = 0): string
    {
        $cats = array_values(array_filter($this->taxonomy->categories($this->kind(), $locale), static fn (array $c): bool => $c['posts'] > 0));
        if ($cats === []) {
            return '';
        }
        $html = '<nav class="k-shop-cats k-posts-cats" aria-label="' . Escaper::attr(t('Categorías')) . '"><ul>';
        foreach ($cats as $c) {
            $html .= '<li><a href="' . Escaper::attr($request->url($this->cards->categoryPath($this->kind(), $locale, $c['slug']))) . '"'
                . ($c['id'] === $current ? ' aria-current="page"' : '') . '>' . Escaper::html($c['name']) . '</a></li>';
        }
        return $html . '</ul></nav>';
    }

    /** @param list<array{0: string, 1: string|null}> $crumbs */
    private function crumbs(Request $request, array $crumbs): string
    {
        $items = '';
        foreach ($crumbs as [$label, $path]) {
            $items .= '<li>' . ($path !== null
                ? '<a href="' . Escaper::attr($request->url($path)) . '">' . Escaper::html($label) . '</a>'
                : '<span aria-current="page">' . Escaper::html($label) . '</span>') . '</li>';
        }
        return '<nav class="k-crumbs" aria-label="' . Escaper::attr(t('Estás en')) . '"><ol>' . $items . '</ol></nav>';
    }

    /**
     * hreflang entre las versiones publicadas (con la dirección del sitio configurada).
     *
     * @param array<string, mixed> $post
     * @return list<array{hreflang: string, href: string}>
     */
    private function alternates(array $post): array
    {
        $base = $this->identity->url();
        if ($base === null || !$this->languages->isMultilingual()) {
            return [];
        }
        $versions = $this->query->publishedTranslations($post['translation_of'] ?? $post['id']);
        if (count($versions) < 2) {
            return [];
        }
        $out = [];
        foreach ($versions as $locale => $slug) {
            $out[] = ['hreflang' => $this->languages->languageOf($locale), 'href' => $base . $this->cards->path($this->kind(), $locale, $slug)];
        }
        if (isset($versions[''])) {
            $out[] = ['hreflang' => 'x-default', 'href' => $base . $this->cards->path($this->kind(), '', $versions[''])];
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function customArchive(int $pageId, string $locale): ?array
    {
        if ($pageId <= 0) {
            return null;
        }
        if ($locale === '') {
            return $this->pages->findPublishedById($pageId);
        }
        $base = $this->pages->findById($pageId);
        $version = $base === null ? null : ($this->pages->translations($base['translation_of'] ?? $base['id'])[$locale] ?? null);
        return $version === null ? null : $this->pages->findPublishedById((int) $version['id']);
    }

    /** @return array<string, mixed> */
    private function meta(string $locale, string $path, int $page, string $description): array
    {
        $base = $this->identity->url();
        return ['locale' => $locale, 'index' => true, 'wide' => true, 'description' => $description,
            'canonical' => $base === null ? null : $base . $path . ($page > 1 ? '?page=' . $page : '')];
    }

    private function pager(Request $request, int $page, int $total, int $perPage): string
    {
        $pages = max(1, (int) ceil($total / $perPage));
        if ($pages < 2) {
            return '';
        }
        $link = static fn (int $n): string => $request->url($request->path()) . ($n > 1 ? '?page=' . $n : '');
        return '<nav class="k-pager" aria-label="' . Escaper::attr(t('Paginación')) . '">'
            . ($page > 1 ? '<a rel="prev" href="' . Escaper::attr($link($page - 1)) . '">' . Escaper::html(t('← Anteriores')) . '</a>' : '')
            . '<span>' . Escaper::html(t('Página {n} de {total}', ['n' => $page, 'total' => $pages])) . '</span>'
            . ($page < $pages ? '<a rel="next" href="' . Escaper::attr($link($page + 1)) . '">' . Escaper::html(t('Siguientes →')) . '</a>' : '')
            . '</nav>';
    }

    private function begin(Request $request): string
    {
        $prefix = (string) $request->attribute('lang', '');
        $locale = $prefix === '' ? '' : ($this->languages->fromPrefix($prefix) ?? '');
        if ($locale !== '') {
            Translator::use($this->languages->translator($locale));
        }
        return $locale;
    }

    private function pageNumber(Request $request): int
    {
        return max(1, min(1000, (int) $request->query('page', 1)));
    }
}
