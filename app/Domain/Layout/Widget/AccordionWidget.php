<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Acordeón o pestañas (V4-c1).
 * - Acordeón: <details>/<summary> nativos, sin JavaScript (con «uno abierto a la vez» por el
 *   atributo name de los <details>).
 * - Pestañas: tabs.js monta la lista de pestañas accesible (role="tablist", flechas del teclado);
 *   sin JavaScript se ven todas las secciones, cada una con su título.
 */
final class AccordionWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'accordion';
    }

    public function label(): string
    {
        return t('Acordeón / pestañas');
    }

    public function schema(): array
    {
        return [
            'items' => ['type' => 'list', 'label' => t('Secciones'), 'max' => 20, 'default' => [
                ['title' => t('Primera sección'), 'content' => '<p>' . Escaper::html(t('Escribe aquí el contenido de la sección.')) . '</p>'],
                ['title' => t('Segunda sección'), 'content' => '<p>' . Escaper::html(t('Escribe aquí el contenido de la sección.')) . '</p>'],
            ], 'item' => [
                'title' => ['type' => 'string', 'label' => t('Título'), 'max' => 120, 'default' => ''],
                'content' => ['type' => 'richtext', 'label' => t('Contenido'), 'max' => 10000, 'default' => ''],
            ]],
            'display' => ['type' => 'enum', 'label' => t('Presentación'), 'values' => ['accordion', 'tabs'], 'labels' => ['accordion' => t('Acordeón (se despliega)'), 'tabs' => t('Pestañas')], 'default' => 'accordion'],
            'first_open' => ['type' => 'bool', 'label' => t('Acordeón: la primera, abierta'), 'default' => true],
            'exclusive' => ['type' => 'bool', 'label' => t('Acordeón: solo una abierta a la vez'), 'default' => false],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $items = array_values(array_filter($props['items'], static fn (array $i): bool => ($i['title'] ?? '') !== ''));
        if ($items === []) {
            return $context->editor ? '<div class="k-image-empty">' . Escaper::html(t('Añade secciones en el panel de la derecha.')) . '</div>' : '';
        }
        $uid = 'k-acc-' . substr(hash('sha256', json_encode($props) . random_bytes(4)), 0, 8);
        if ($props['display'] === 'tabs') {
            $panels = '';
            foreach ($items as $i => $item) {
                $panels .= '<section class="k-tab-panel" id="' . $uid . '-p' . $i . '" data-k-tab-title="' . Escaper::attr($item['title']) . '">'
                    . '<h3 class="k-tab-heading">' . Escaper::html($item['title']) . '</h3>'
                    . '<div class="k-rich">' . WidgetHtml::rich((string) ($item['content'] ?? ''), $context) . '</div></section>';
            }
            return '<div class="k-tabs" data-k-tabs="' . $uid . '">' . $panels . '</div>';
        }
        $out = '';
        $name = $props['exclusive'] ? ' name="' . $uid . '"' : '';
        foreach ($items as $i => $item) {
            $out .= '<details class="k-acc-item"' . $name . ($i === 0 && $props['first_open'] ? ' open' : '') . '>'
                . '<summary class="k-acc-title">' . Escaper::html($item['title']) . '</summary>'
                . '<div class="k-acc-body k-rich">' . WidgetHtml::rich((string) ($item['content'] ?? ''), $context) . '</div></details>';
        }
        return '<div class="k-accordion">' . $out . '</div>';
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
        return ['js' => ['assets/js/site/tabs.js']];
    }

    public function translatable(): array
    {
        return ['items.*.title' => 'text', 'items.*.content' => 'html'];
    }
}
