<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Imagen de la biblioteca de medios (L3a, ADR-0027). Responsive con srcset de los derivados
 * WebP, ancho y alto reales (sin saltos de maquetación) y carga diferida. Un GIF animado se
 * sirve tal cual (reescrito por GifSanitizer) para conservar la animación.
 */
final class ImageWidget implements WidgetInterface, TranslatableWidget
{
    public const RATIOS = ['auto', '1:1', '4:3', '3:2', '16:9', '21:9', '3:4', '2:3', '9:16'];

    public function name(): string
    {
        return 'image';
    }

    public function label(): string
    {
        return t('Imagen');
    }

    public function schema(): array
    {
        return [
            'media' => ['type' => 'media', 'label' => t('Imagen'), 'kinds' => ['image', 'gif']],
            'alt' => ['type' => 'string', 'label' => t('Texto alternativo (si se deja vacío, el de la biblioteca)'), 'max' => 300, 'default' => ''],
            'decorative' => ['type' => 'bool', 'label' => t('Decorativa (los lectores de pantalla la ignoran)'), 'default' => false],
            'ratio' => ['type' => 'enum', 'label' => t('Proporción'), 'values' => self::RATIOS, 'default' => 'auto'],
            'fit' => ['type' => 'enum', 'label' => t('Encaje (con proporción fija)'), 'values' => ['cover', 'contain'], 'default' => 'cover'],
            'caption' => ['type' => 'string', 'label' => t('Pie de foto'), 'max' => 300, 'default' => ''],
            'link' => ['type' => 'url', 'label' => t('Enlace al pulsarla (opcional)')],
            'target' => ['type' => 'enum', 'label' => t('Abrir el enlace en'), 'values' => ['_self', '_blank'], 'default' => '_self'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $media = isset($props['media']) ? ($context->media[$props['media']] ?? null) : null;
        if ($media === null) {
            if (!$context->editor) {
                return '';
            }
            $text = isset($props['media']) ? t('La imagen ya no existe en la biblioteca: elige otra.') : t('Elige una imagen en el inspector o suelta aquí un archivo.');
            return '<div class="k-image-empty">' . Escaper::html($text) . '</div>';
        }

        $alt = $props['decorative'] ? '' : ($props['alt'] !== '' ? $props['alt'] : (string) $media['alt']);
        $img = $this->img($media, $alt, $context);
        if (isset($props['link'])) {
            $url = $context->url(Escaper::safeUrl((string) $props['link']));
            $blank = $props['target'] === '_blank' ? ' target="_blank" rel="noopener noreferrer"' : '';
            // En el editor el enlace no navega (el lienzo intercepta los clics), pero se ve igual.
            $img = '<a class="k-image-link" href="' . Escaper::attr($url) . '"' . $blank . '>' . $img . '</a>';
        }
        $classes = 'k-image k-ratio-' . str_replace(':', '-', (string) $props['ratio']) . ' k-fit-' . $props['fit'];
        $caption = $props['caption'] !== '' ? '<figcaption>' . Escaper::html($props['caption']) . '</figcaption>' : '';
        return '<figure class="' . Escaper::attr($classes) . '">' . $img . $caption . '</figure>';
    }

    /** @param array<string, mixed> $media */
    private function img(array $media, string $alt, RenderContext $context): string
    {
        return MediaPicture::img($media, $alt, $context, '(max-width: 1200px) 100vw, 1200px');
    }

    public function declarations(array $props): array
    {
        return [];
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'position', 'color', 'layer'];
    }

    public function assets(): array
    {
        return [];
    }

    public function translatable(): array
    {
        return ['alt' => 'text', 'caption' => 'text'];
    }
}
