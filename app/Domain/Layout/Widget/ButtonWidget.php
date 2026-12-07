<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

final class ButtonWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'button';
    }

    public function label(): string
    {
        return t('Botón');
    }

    public function schema(): array
    {
        return [
            'label' => ['type' => 'string', 'label' => t('Texto'), 'required' => true, 'max' => 80, 'inline' => true],
            'url' => ['type' => 'url', 'label' => t('Enlace'), 'required' => true],
            'target' => ['type' => 'enum', 'label' => t('Abrir en'), 'values' => ['_self', '_blank'], 'default' => '_self'],
            'variant' => ['type' => 'enum', 'label' => t('Estilo'), 'values' => ['primary', 'secondary', 'link'], 'default' => 'primary'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $url = $context->url(Escaper::safeUrl((string) $props['url']));
        $blank = $props['target'] === '_blank' ? ' target="_blank" rel="noopener noreferrer"' : '';
        return '<a class="k-button k-button-' . Escaper::attr($props['variant']) . '" href="' . Escaper::attr($url) . '"' . $blank
            . ($context->editor ? ' data-k-prop="label"' : '') . '>'
            . Escaper::html($props['label']) . '</a>';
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
        return ['label' => 'text'];
    }
}
