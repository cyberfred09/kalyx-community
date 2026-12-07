<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Domain\Layout\Icons;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/** Icono SVG del conjunto propio (V4-c1), con fondo opcional y enlace. Toma el color del texto o del acento. */
final class IconWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'icon';
    }

    public function label(): string
    {
        return t('Icono');
    }

    public function schema(): array
    {
        return [
            'icon' => ['type' => 'enum', 'label' => t('Icono'), 'values' => Icons::keys(), 'labels' => Icons::labels(), 'default' => 'star'],
            'size' => ['type' => 'int', 'label' => t('Tamaño (px)'), 'min' => 16, 'max' => 160, 'default' => 40],
            'shape' => ['type' => 'enum', 'label' => t('Fondo'), 'values' => ['none', 'circle', 'square'], 'labels' => ['none' => t('Sin fondo'), 'circle' => t('Círculo'), 'square' => t('Cuadrado (esquinas del tema)')], 'default' => 'none'],
            'accent' => ['type' => 'bool', 'label' => t('Con el color de acento del tema'), 'default' => true],
            'label' => ['type' => 'string', 'label' => t('Texto para lectores de pantalla (vacío = decorativo)'), 'max' => 80, 'default' => ''],
            'link' => ['type' => 'url', 'label' => t('Enlace al pulsarlo (opcional)')],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $class = 'k-icon-box k-icon-' . $props['shape'] . ($props['accent'] ? ' k-icon-accent' : '');
        $svg = Icons::svg((string) $props['icon'], (string) $props['label']);
        if (isset($props['link']) && $props['link'] !== '') {
            return '<a class="' . $class . '" href="' . WidgetHtml::href((string) $props['link'], $context) . '">' . $svg . '</a>';
        }
        return '<span class="' . $class . '">' . $svg . '</span>';
    }

    public function declarations(array $props): array
    {
        return ['--k-icon-size' => (int) $props['size'] . 'px'];
    }

    public function styleGroups(): array
    {
        return ['spacing', 'position', 'color', 'layer'];
    }

    public function assets(): array
    {
        return [];
    }

    public function translatable(): array
    {
        return ['label' => 'text'];
    }
}
