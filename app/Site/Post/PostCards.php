<?php
declare(strict_types=1);

namespace Kalyx\Site\Post;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\MediaProvider;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Layout\Widget\MediaPicture;
use Kalyx\Domain\Post\PostKind;
use Kalyx\Domain\Post\PostQuery;
use Kalyx\Domain\Site\PublicRoutes;

defined('KALYX_ENTRY') || exit;

/**
 * Tarjetas de entradas y noticias (v5, V5-b, B4) para el archivo y el widget «Entradas y noticias»:
 * lista, rejilla, carrusel (carousel.js) o «destacada grande + el resto». Todo escapado; sin
 * JavaScript se ve completo (el carrusel se desplaza con scroll-snap).
 */
final class PostCards
{
    public const LAYOUTS = ['list', 'grid', 'carousel', 'featured'];
    /** Qué se enseña de cada una. */
    public const SHOW = ['cover' => true, 'excerpt' => true, 'date' => true, 'author' => false, 'category' => true];

    public function __construct(
        private readonly MediaProvider $media,
        private readonly PublicRoutes $routes,
        private readonly PostQuery $query,
    ) {
    }

    /** Ruta pública de una publicación. */
    public function path(string $kind, string $locale, string $slug): string
    {
        return $this->routes->path(PostKind::module($kind), $locale, $slug);
    }

    /** Ruta pública de una categoría. */
    public function categoryPath(string $kind, string $locale, string $slug): string
    {
        return $this->routes->path(PostKind::module($kind), $locale, 'category', $slug);
    }

    /**
     * @param list<array<string, mixed>> $rows de PostQuery
     * @param array<string, bool> $show claves de SHOW
     */
    public function html(array $rows, RenderContext $context, string $layout = 'grid', int $columns = 3, array $show = self::SHOW, int $headingLevel = 2, string $label = ''): string
    {
        if ($rows === []) {
            return '';
        }
        $layout = in_array($layout, self::LAYOUTS, true) ? $layout : 'grid';
        $show += self::SHOW;
        $covers = $show['cover'] ? $this->media->views(array_values(array_filter(array_column($rows, 'cover_media_id')))) : [];
        $cards = [];
        foreach ($rows as $i => $row) {
            $big = $layout === 'featured' && $i === 0;
            $cards[] = '<li class="k-post-item' . ($big ? ' is-big' : '') . '">' . $this->card($row, $context, $covers, $show, $headingLevel, $big) . '</li>';
        }
        $classes = 'k-posts k-posts-' . $layout . ' k-posts-cols-' . max(1, min(4, $columns));
        if ($layout !== 'carousel' || count($rows) < 2) {
            return '<ul class="' . $classes . '">' . implode('', $cards) . '</ul>';
        }
        return '<div class="' . $classes . ' k-carousel" data-k-carousel data-transition="slide" role="region" aria-roledescription="' . Escaper::attr(t('carrusel')) . '"'
            . ' aria-label="' . Escaper::attr($label !== '' ? $label : t('Publicaciones')) . '"><ul class="k-posts-track k-carousel-track" tabindex="0">' . implode('', $cards) . '</ul></div>';
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, array<string, mixed>> $covers
     * @param array<string, bool> $show
     */
    private function card(array $row, RenderContext $context, array $covers, array $show, int $headingLevel, bool $big): string
    {
        $href = Escaper::attr($context->url($this->path((string) $row['kind'], (string) $row['locale'], (string) $row['slug'])));
        $h = 'h' . max(2, min(4, $headingLevel));
        $html = '<article class="k-post-card">';
        if ($show['cover']) {
            $cover = $row['cover_media_id'] !== null ? ($covers[$row['cover_media_id']] ?? null) : null;
            // La imagen repite el enlace del título: fuera del orden de tabulación y sin texto propio.
            $html .= '<a class="k-post-cover" href="' . $href . '" tabindex="-1" aria-hidden="true">' . ($cover !== null
                ? MediaPicture::img($cover, '', $context, $big ? '(max-width: 768px) 100vw, 800px' : '(max-width: 640px) 100vw, 400px', true, 'k-post-img')
                : '<span class="k-post-noimg"></span>') . '</a>';
        }
        $html .= '<div class="k-post-body">';
        $meta = [];
        if ($show['category'] && $row['categories'] !== []) {
            $c = $row['categories'][0];
            $meta[] = '<a class="k-post-cat" href="' . Escaper::attr($context->url($this->categoryPath((string) $row['kind'], (string) $row['locale'], (string) $c['slug']))) . '">' . Escaper::html((string) $c['name']) . '</a>';
        }
        if ($this->query->isFeatured($row)) {
            $meta[] = '<span class="k-post-badge">' . Escaper::html(t('Destacada')) . '</span>';
        }
        if ($meta !== []) {
            $html .= '<p class="k-post-meta">' . implode(' ', $meta) . '</p>';
        }
        $html .= '<' . $h . ' class="k-post-title"><a href="' . $href . '">' . Escaper::html((string) $row['title']) . '</a></' . $h . '>';
        if ($show['excerpt'] && $row['excerpt'] !== '') {
            $html .= '<p class="k-post-excerpt">' . Escaper::html((string) $row['excerpt']) . '</p>';
        }
        $by = [];
        if ($show['date'] && $row['published_at'] !== null) {
            $by[] = self::time($row['published_at']);
        }
        if ($show['author'] && $row['author'] !== '') {
            $by[] = '<span class="k-post-author">' . Escaper::html((string) $row['author']) . '</span>';
        }
        if ($by !== []) {
            $html .= '<p class="k-post-byline">' . implode(' · ', $by) . '</p>';
        }
        return $html . '</div></article>';
    }

    /** <time> con la fecha en el formato del idioma y el valor ISO para las máquinas. */
    public static function time(mixed $at): string
    {
        $ts = \Kalyx\Domain\Post\PostService::unix($at);
        return $ts === null ? '' : '<time datetime="' . Escaper::attr(gmdate('Y-m-d\TH:i:s\Z', $ts)) . '">' . Escaper::html(tdate((string) $at, 'date')) . '</time>';
    }

    /**
     * Minutos de lectura del cuerpo (≈ 200 palabras por minuto, como mínimo 1).
     *
     * @param array<string, mixed> $body
     */
    public static function readingMinutes(array $body): int
    {
        $words = 0;
        $walk = static function (mixed $node) use (&$walk, &$words): void {
            if (!is_array($node)) {
                return;
            }
            foreach ($node as $key => $value) {
                if (is_string($value) && in_array($key, ['html', 'text', 'title', 'body', 'question', 'answer', 'quote', 'caption'], true)) {
                    $words += count(preg_split('/\s+/u', trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')), -1, PREG_SPLIT_NO_EMPTY) ?: []);
                } elseif (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($body['spaces'] ?? []);
        return max(1, (int) round($words / 200));
    }
}
