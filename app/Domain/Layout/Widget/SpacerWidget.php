<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

final class SpacerWidget implements WidgetInterface
{
    public function name(): string
    {
        return 'spacer';
    }

    public function label(): string
    {
        return t('Espacio');
    }

    public function schema(): array
    {
        return [
            'height' => ['type' => 'int', 'label' => t('Altura (px)'), 'min' => 0, 'max' => 400, 'default' => 32],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        return '';
    }

    public function declarations(array $props): array
    {
        return ['height' => ((int) $props['height']) . 'px'];
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'layer'];
    }

    public function assets(): array
    {
        return [];
    }
}
