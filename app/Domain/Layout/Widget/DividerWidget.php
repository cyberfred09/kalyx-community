<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

final class DividerWidget implements WidgetInterface
{
    public function name(): string
    {
        return 'divider';
    }

    public function label(): string
    {
        return t('Separador');
    }

    public function schema(): array
    {
        return [
            'thickness' => ['type' => 'int', 'label' => t('Grosor (px)'), 'min' => 1, 'max' => 16, 'default' => 1],
            'color' => ['type' => 'color', 'label' => t('Color'), 'default' => '#e5e7eb'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        return '<hr class="k-divider">';
    }

    /** El <hr> toma el grosor y el color del contenedor (site.css: .k-divider). */
    public function declarations(array $props): array
    {
        return ['--k-divider-width' => ((int) $props['thickness']) . 'px', 'color' => (string) $props['color']];
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'position', 'color', 'layer'];
    }

    public function assets(): array
    {
        return [];
    }
}
