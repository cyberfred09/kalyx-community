<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Preguntas frecuentes (V4-c1): acordeón nativo (<details>) con los datos estructurados de
 * schema.org FAQPage como microdatos (itemscope/itemprop), que los buscadores leen igual que
 * JSON-LD y no necesitan ningún <script>.
 */
final class FaqWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'faq';
    }

    public function label(): string
    {
        return t('Preguntas frecuentes');
    }

    public function schema(): array
    {
        return [
            'items' => ['type' => 'list', 'label' => t('Preguntas'), 'max' => 40, 'default' => [
                ['question' => t('¿Cuánto tarda?'), 'answer' => '<p>' . Escaper::html(t('Escribe aquí la respuesta.')) . '</p>'],
                ['question' => t('¿Cómo puedo pagar?'), 'answer' => '<p>' . Escaper::html(t('Escribe aquí la respuesta.')) . '</p>'],
            ], 'item' => [
                'question' => ['type' => 'string', 'label' => t('Pregunta'), 'max' => 200, 'default' => ''],
                'answer' => ['type' => 'richtext', 'label' => t('Respuesta'), 'max' => 5000, 'default' => ''],
            ]],
            'structured' => ['type' => 'bool', 'label' => t('Marcar como preguntas frecuentes para los buscadores (una vez por página)'), 'default' => true],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $items = array_values(array_filter($props['items'], static fn (array $i): bool => ($i['question'] ?? '') !== ''));
        if ($items === []) {
            return $context->editor ? '<div class="k-image-empty">' . Escaper::html(t('Añade preguntas en el panel de la derecha.')) . '</div>' : '';
        }
        $md = (bool) $props['structured'];
        $out = '';
        foreach ($items as $item) {
            $out .= '<details class="k-acc-item"' . ($md ? ' itemscope itemprop="mainEntity" itemtype="https://schema.org/Question"' : '') . '>'
                . '<summary class="k-acc-title"' . ($md ? ' itemprop="name"' : '') . '>' . Escaper::html($item['question']) . '</summary>'
                . '<div class="k-acc-body k-rich"' . ($md ? ' itemscope itemprop="acceptedAnswer" itemtype="https://schema.org/Answer"' : '') . '>'
                . ($md ? '<div itemprop="text">' : '') . WidgetHtml::rich((string) ($item['answer'] ?? ''), $context) . ($md ? '</div>' : '') . '</div></details>';
        }
        return '<div class="k-accordion k-faq"' . ($md ? ' itemscope itemtype="https://schema.org/FAQPage"' : '') . '>' . $out . '</div>';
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
        return ['items.*.question' => 'text', 'items.*.answer' => 'html'];
    }
}
