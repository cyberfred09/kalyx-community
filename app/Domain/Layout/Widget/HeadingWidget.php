<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

final class HeadingWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'heading';
    }

    public function label(): string
    {
        return t('Título');
    }

    public function schema(): array
    {
        return [
            'text' => ['type' => 'string', 'label' => t('Texto'), 'required' => true, 'max' => 200, 'inline' => true],
            'level' => ['type' => 'int', 'label' => t('Nivel'), 'min' => 1, 'max' => 6, 'default' => 2],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $level = (int) $props['level'];
        $mark = $context->editor ? ' data-k-prop="text"' : ''; // edición en el lienzo (ADR-0023)
        return "<h{$level} class=\"k-heading\"{$mark}>" . Escaper::html($props['text']) . "</h{$level}>";
    }

    public function declarations(array $props): array
    {
        return [];
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'position', 'color', 'typography', 'layer'];
    }

    public function assets(): array
    {
        return [];
    }

    public function translatable(): array
    {
        return ['text' => 'text'];
    }
}
