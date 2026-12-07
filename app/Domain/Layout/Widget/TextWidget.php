<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Texto enriquecido. El HTML llega ya saneado por PropsValidator (HtmlSanitizer,
 * ADR-0017): solo etiquetas de la lista blanca y href validados.
 */
final class TextWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'text';
    }

    public function label(): string
    {
        return t('Texto');
    }

    public function schema(): array
    {
        return [
            'html' => ['type' => 'richtext', 'label' => t('Contenido'), 'max' => 20000, 'default' => '', 'inline' => true],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        // Enlaces internos relativos a la carpeta de instalación.
        $html = (string) preg_replace_callback(
            '~<a href="(/(?!/)[^"]*)"~',
            static fn (array $m): string => '<a href="'
                . Escaper::attr($context->url(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'))) . '"',
            (string) $props['html']
        );
        // En el editor, data-k-prop indica qué elemento se edita con doble clic sobre el lienzo (ADR-0023).
        return '<div class="k-text"' . ($context->editor ? ' data-k-prop="html"' : '') . '>' . $html . '</div>';
    }

    public function declarations(array $props): array
    {
        return [];
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'position', 'color', 'typography', 'lists', 'layer'];
    }

    public function assets(): array
    {
        return [];
    }

    public function translatable(): array
    {
        return ['html' => 'html'];
    }
}
