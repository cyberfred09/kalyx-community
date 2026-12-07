<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Galería (L3b, ampliada en V4-c3a). Modos: rejilla, mosaico (columnas CSS), justificada (filas
 * de la misma altura), carrusel (scroll-snap + carousel.js) y «antes y después» (las dos
 * primeras imágenes con un deslizador). gallery.js añade el visor a pantalla completa (teclado,
 * gestos y zoom), los filtros por etiquetas, las proporciones exactas de la justificada y el
 * deslizador. Sin JavaScript todo se ve: el visor es un enlace a la imagen grande, los filtros no
 * aparecen y «antes y después» queda a la mitad.
 */
final class GalleryWidget implements WidgetInterface, TranslatableWidget
{
    public const JS = 'assets/js/site/gallery.js';

    private const MODES = ['grid', 'masonry', 'justified', 'carousel', 'compare'];

    public function name(): string
    {
        return 'gallery';
    }

    public function label(): string
    {
        return t('Galería');
    }

    public function schema(): array
    {
        return [
            'items' => ['type' => 'list', 'label' => t('Imágenes'), 'max' => 60, 'default' => [], 'item' => [
                'media' => ['type' => 'media', 'label' => t('Imagen'), 'kinds' => ['image', 'gif'], 'required' => true],
                'caption' => ['type' => 'string', 'label' => t('Pie de foto'), 'max' => 200, 'default' => ''],
                'link' => ['type' => 'url', 'label' => t('Enlace (opcional)')],
                'tags' => ['type' => 'string', 'label' => t('Etiquetas para filtrar (separadas por comas)'), 'max' => 120, 'default' => ''],
            ]],
            'mode' => ['type' => 'enum', 'label' => t('Modo'), 'values' => self::MODES, 'labels' => [
                'grid' => t('Rejilla'), 'masonry' => t('Mosaico'), 'justified' => t('Justificada (filas de la misma altura)'),
                'carousel' => t('Carrusel'), 'compare' => t('Antes y después (las dos primeras imágenes)'),
            ], 'default' => 'grid'],
            'columns' => ['type' => 'int', 'label' => t('Columnas (escritorio)'), 'min' => 1, 'max' => 6, 'default' => 3],
            'columns_mobile' => ['type' => 'int', 'label' => t('Columnas (móvil)'), 'min' => 1, 'max' => 3, 'default' => 2],
            'ratio' => ['type' => 'enum', 'label' => t('Proporción'), 'values' => ['auto', '1:1', '4:3', '3:2', '16:9'], 'default' => '1:1'],
            'row_height' => ['type' => 'int', 'label' => t('Justificada: alto de las filas (px)'), 'min' => 120, 'max' => 480, 'default' => 240],
            'gap' => ['type' => 'int', 'label' => t('Separación (px)'), 'min' => 0, 'max' => 48, 'default' => 8],
            'lightbox' => ['type' => 'bool', 'label' => t('Ampliar al pulsar (visor a pantalla completa)'), 'default' => true],
            'hover' => ['type' => 'enum', 'label' => t('Al pasar el ratón'), 'values' => ['none', 'zoom', 'overlay'], 'labels' => [
                'none' => t('Nada'), 'zoom' => t('Acercar la imagen'), 'overlay' => t('Mostrar el pie de foto encima'),
            ], 'default' => 'none'],
            'filters' => ['type' => 'bool', 'label' => t('Botones para filtrar por etiquetas'), 'default' => false],
            'autoplay' => ['type' => 'bool', 'label' => t('Carrusel: avance automático'), 'default' => false],
            'interval' => ['type' => 'int', 'label' => t('Carrusel: segundos por imagen'), 'min' => 2, 'max' => 20, 'default' => 5],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $mode = in_array($props['mode'] ?? 'grid', self::MODES, true) ? $props['mode'] : 'grid';
        $lightbox = ($props['lightbox'] ?? true) && !$context->editor;
        $images = [];
        foreach ($props['items'] as $item) {
            $media = $context->media[$item['media']] ?? null;
            if ($media !== null) {
                $images[] = ['item' => $item, 'media' => $media];
            }
        }
        if ($images === []) {
            return $context->editor ? '<div class="k-image-empty">' . Escaper::html(t('Añade imágenes a la galería en el inspector.')) . '</div>' : '';
        }
        if ($mode === 'compare') {
            if (count($images) >= 2) {
                return $this->compare($images[0], $images[1], $props, $context);
            }
            $mode = 'grid';
        }

        $sizes = '(max-width: 640px) ' . (int) round(100 / $props['columns_mobile']) . 'vw, ' . (int) round(1200 / $props['columns']) . 'px';
        if ($mode === 'justified') {
            $sizes = '(max-width: 640px) 60vw, ' . (int) round(($props['row_height'] ?? 240) * 2) . 'px';
        }
        $items = [];
        $tags = [];
        foreach ($images as ['item' => $item, 'media' => $media]) {
            $img = MediaPicture::img($media, (string) $media['alt'], $context, $sizes);
            $full = $lightbox && !isset($item['link']) ? MediaPicture::largestUrl($media, $context) : '';
            if (isset($item['link'])) {
                $img = '<a href="' . Escaper::attr($context->url(Escaper::safeUrl((string) $item['link']))) . '">' . $img . '</a>';
            } elseif ($full !== '') {
                $img = '<a href="' . Escaper::attr($full) . '" class="k-gallery-zoom" data-k-lightbox>' . $img . '</a>';
            }
            $caption = $item['caption'] !== '' ? '<figcaption>' . Escaper::html($item['caption']) . '</figcaption>' : '';
            $own = self::tags((string) ($item['tags'] ?? ''));
            $tags += $own;
            $data = $own !== [] ? ' data-k-tags="' . Escaper::attr(implode('|', array_keys($own))) . '"' : '';
            $items[] = '<li class="k-gallery-item"' . $data . '><figure>' . $img . $caption . '</figure></li>';
        }

        $ratio = ' k-ratio-' . ($mode === 'masonry' || $mode === 'justified' ? 'auto' : str_replace(':', '-', (string) $props['ratio']));
        $hover = $props['hover'] ?? 'none';
        $wrap = '<div class="k-gallery-wrap k-gallery-hover-' . Escaper::attr($hover) . '" data-k-gallery>';
        $filters = '';
        if (($props['filters'] ?? false) && $tags !== [] && $mode !== 'carousel') {
            $buttons = '<button type="button" class="k-gallery-filter" data-k-filter="" aria-pressed="true">' . Escaper::html(t('Todas')) . '</button>';
            foreach ($tags as $key => $label) {
                $buttons .= '<button type="button" class="k-gallery-filter" data-k-filter="' . Escaper::attr($key) . '" aria-pressed="false">' . Escaper::html($label) . '</button>';
            }
            // Ocultos hasta que gallery.js los active: sin JavaScript no harían nada.
            $filters = '<div class="k-gallery-filters" role="group" aria-label="' . Escaper::attr(t('Filtrar la galería')) . '" hidden>' . $buttons . '</div>';
        }
        if ($mode !== 'carousel') {
            return $wrap . $filters . '<ul class="k-gallery k-gallery-' . $mode . $ratio . '">' . implode('', $items) . '</ul></div>';
        }
        $auto = $props['autoplay'] && !$context->editor ? ' data-autoplay="' . (int) $props['interval'] . '"' : '';
        return $wrap . '<div class="k-carousel" data-k-carousel' . $auto . ' role="region" aria-roledescription="' . Escaper::attr(t('carrusel')) . '" aria-label="' . Escaper::attr(t('Galería')) . '">'
            . '<ul class="k-gallery k-carousel-track' . $ratio . '" tabindex="0">' . implode('', $items) . '</ul></div></div>';
    }

    /**
     * «Antes y después»: la segunda imagen debajo y la primera recortada encima; el deslizador
     * (un <input type="range"> nativo, accesible con teclado) mueve el corte con gallery.js.
     *
     * @param array{item: array<string, mixed>, media: array<string, mixed>} $before
     * @param array{item: array<string, mixed>, media: array<string, mixed>} $after
     * @param array<string, mixed> $props
     */
    private function compare(array $before, array $after, array $props, RenderContext $context): string
    {
        $label = static fn (array $img, string $default): string => '<span class="k-compare-label">'
            . Escaper::html($img['item']['caption'] !== '' ? $img['item']['caption'] : $default) . '</span>';
        $ratio = ' k-ratio-' . str_replace(':', '-', (string) $props['ratio']);
        return '<div class="k-compare' . $ratio . '" data-k-compare>'
            . '<figure class="k-compare-layer k-compare-after">' . MediaPicture::img($after['media'], (string) $after['media']['alt'], $context, '(max-width: 1200px) 100vw, 1200px') . $label($after, t('Después')) . '</figure>'
            . '<figure class="k-compare-layer k-compare-before">' . MediaPicture::img($before['media'], (string) $before['media']['alt'], $context, '(max-width: 1200px) 100vw, 1200px') . $label($before, t('Antes')) . '</figure>'
            . '<span class="k-compare-handle" aria-hidden="true"></span>'
            . '<input class="k-compare-range" type="range" min="0" max="100" value="50" aria-label="' . Escaper::attr(t('Comparar antes y después')) . '">'
            . '</div>';
    }

    /**
     * Etiquetas de una imagen: clave en minúsculas => texto tal como se escribió (la primera vez).
     *
     * @return array<string, string>
     */
    private static function tags(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $tag) {
            $tag = trim($tag);
            if ($tag === '') {
                continue;
            }
            $key = mb_strtolower($tag);
            $key = (string) preg_replace('/[^\p{L}\p{N}]+/u', '-', $key);
            $key = trim($key, '-');
            if ($key !== '' && !isset($out[$key])) {
                $out[$key] = $tag;
            }
        }
        return $out;
    }

    public function declarations(array $props): array
    {
        return ['--k-cols' => (string) $props['columns'], '--k-cols-sm' => (string) $props['columns_mobile'],
            '--k-gap' => $props['gap'] === 0 ? '0' : $props['gap'] . 'px']
            + (isset($props['row_height']) ? ['--k-row-h' => (int) $props['row_height'] . 'px'] : []);
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'position', 'color', 'layer'];
    }

    public function assets(): array
    {
        return ['js' => ['assets/js/site/carousel.js', self::JS]];
    }

    public function translatable(): array
    {
        return ['items.*.caption' => 'text', 'items.*.tags' => 'text'];
    }
}
