<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Cinta de logos (V4-c2): logos de clientes o socios, en una cinta que se desplaza sola (solo
 * CSS: dos copias de la lista y translateX) o quietos en fila. La copia va oculta a los lectores
 * de pantalla y fuera del orden del tabulador; con «reducir movimiento» y en el editor, en fila.
 */
final class LogosWidget implements WidgetInterface, TranslatableWidget
{
    /** Logos mínimos por copia para que la cinta no deje hueco en pantallas anchas. */
    private const MIN_PER_LOOP = 8;

    public function name(): string
    {
        return 'logos';
    }

    public function label(): string
    {
        return t('Cinta de logos');
    }

    public function schema(): array
    {
        return [
            'items' => ['type' => 'list', 'label' => t('Logos'), 'max' => 24, 'default' => [], 'item' => [
                'media' => ['type' => 'media', 'label' => t('Logo'), 'kinds' => ['image']],
                'name' => ['type' => 'string', 'label' => t('Nombre (texto alternativo)'), 'max' => 80, 'default' => ''],
                'link' => ['type' => 'url', 'label' => t('Enlace')],
            ]],
            'mode' => ['type' => 'enum', 'label' => t('Mostrar'), 'values' => ['marquee', 'row'], 'labels' => ['marquee' => t('Cinta en movimiento'), 'row' => t('Fila quieta')], 'default' => 'marquee'],
            'speed' => ['type' => 'int', 'label' => t('Segundos por vuelta'), 'min' => 10, 'max' => 120, 'default' => 30],
            'height' => ['type' => 'int', 'label' => t('Alto de los logos (px)'), 'min' => 20, 'max' => 120, 'default' => 44],
            'grayscale' => ['type' => 'bool', 'label' => t('En gris (color al pasar el ratón)'), 'default' => true],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $logos = [];
        foreach ($props['items'] as $item) {
            $media = isset($item['media']) ? ($context->media[$item['media']] ?? null) : null;
            if ($media !== null) {
                $logos[] = ['media' => $media, 'name' => (string) ($item['name'] ?? ''), 'link' => $item['link'] ?? null];
            }
        }
        if ($logos === []) {
            return $context->editor ? '<div class="k-image-empty">' . Escaper::html(t('Añade logos de la biblioteca en el panel de la derecha.')) . '</div>' : '';
        }
        $classes = 'k-logos' . ($props['grayscale'] ? ' k-logos-gray' : '');
        if ($props['mode'] !== 'marquee' || $context->editor) {
            return '<div class="' . $classes . ' k-logos-row"><ul class="k-logos-list">' . $this->items($logos, $context, false) . '</ul></div>';
        }
        // Cada copia repite los logos hasta llenar la vuelta; las repeticiones son decorativas.
        $first = $this->items($logos, $context, false);
        $repeat = (int) ceil(self::MIN_PER_LOOP / count($logos)) - 1;
        $fill = str_repeat($this->items($logos, $context, true), max(0, $repeat));
        $copy = $this->items($logos, $context, true);
        return '<div class="' . $classes . ' k-logos-marquee"><div class="k-logos-track">'
            . '<ul class="k-logos-list">' . $first . $fill . '</ul>'
            . '<ul class="k-logos-list" aria-hidden="true">' . $copy . $fill . '</ul></div></div>';
    }

    /** @param list<array{media: array<string, mixed>, name: string, link: ?string}> $logos */
    private function items(array $logos, RenderContext $context, bool $decorative): string
    {
        $out = '';
        foreach ($logos as $logo) {
            $alt = $decorative ? '' : ($logo['name'] !== '' ? $logo['name'] : (string) ($logo['media']['alt'] ?? ''));
            $img = MediaPicture::img($logo['media'], $alt, $context, '240px', true, 'k-logo-img');
            if ($logo['link'] !== null && $logo['link'] !== '') {
                $img = '<a href="' . WidgetHtml::href($logo['link'], $context) . '"' . ($decorative ? ' tabindex="-1"' : '') . '>' . $img . '</a>';
            }
            $out .= '<li class="k-logo"' . ($decorative ? ' aria-hidden="true"' : '') . '>' . $img . '</li>';
        }
        return $out;
    }

    public function declarations(array $props): array
    {
        return ['--k-logo-h' => (int) $props['height'] . 'px', '--k-marquee-dur' => (int) $props['speed'] . 's'];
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
        return ['items.*.name' => 'text'];
    }
}
