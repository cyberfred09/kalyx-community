<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\Icons;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Línea de tiempo (V4-c2): hitos con fecha, título, texto e icono opcional, en una línea a la
 * izquierda o alternando a los dos lados (en móvil, siempre a la izquierda). Solo HTML y CSS.
 */
final class TimelineWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'timeline';
    }

    public function label(): string
    {
        return t('Línea de tiempo');
    }

    public function schema(): array
    {
        $icons = ['' => t('Sin icono')] + Icons::labels();
        return [
            'items' => ['type' => 'list', 'label' => t('Hitos'), 'max' => 24, 'default' => [
                ['date' => '2019', 'title' => t('Empezamos'), 'text' => t('Cuenta cómo empezó todo.'), 'icon' => 'rocket'],
                ['date' => '2022', 'title' => t('Crecemos'), 'text' => t('Un momento importante: un cliente, un premio o un local nuevo.'), 'icon' => 'chart'],
                ['date' => '2026', 'title' => t('Hoy'), 'text' => t('Dónde estáis ahora y hacia dónde vais.'), 'icon' => 'target'],
            ], 'item' => [
                'date' => ['type' => 'string', 'label' => t('Fecha'), 'max' => 40, 'default' => ''],
                'title' => ['type' => 'string', 'label' => t('Título'), 'max' => 120, 'default' => ''],
                'text' => ['type' => 'string', 'label' => t('Texto'), 'max' => 600, 'multiline' => true, 'default' => ''],
                'icon' => ['type' => 'enum', 'label' => t('Icono'), 'values' => array_keys($icons), 'labels' => $icons, 'default' => ''],
            ]],
            'layout' => ['type' => 'enum', 'label' => t('Disposición'), 'values' => ['left', 'alternate'], 'labels' => ['left' => t('Línea a la izquierda'), 'alternate' => t('Alternando a los dos lados')], 'default' => 'alternate'],
            'style' => ['type' => 'enum', 'label' => t('Aspecto'), 'values' => ['card', 'plain'], 'labels' => ['card' => t('Tarjeta (fondo, borde y sombra del tema)'), 'plain' => t('Sin caja')], 'default' => 'card'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        if ($props['items'] === []) {
            return $context->editor ? '<div class="k-image-empty">' . Escaper::html(t('Añade hitos en el panel de la derecha.')) . '</div>' : '';
        }
        $out = '';
        foreach ($props['items'] as $item) {
            $dot = '<span class="k-tl-dot' . (($item['icon'] ?? '') !== '' ? ' has-icon' : '') . '" aria-hidden="true">' . (($item['icon'] ?? '') !== '' ? Icons::svg((string) $item['icon']) : '') . '</span>';
            $body = ($item['date'] ?? '') !== '' ? '<p class="k-tl-date">' . Escaper::html($item['date']) . '</p>' : '';
            if (($item['title'] ?? '') !== '') {
                $body .= '<h3 class="k-tl-title">' . Escaper::html($item['title']) . '</h3>';
            }
            if (($item['text'] ?? '') !== '') {
                $body .= '<p class="k-tl-text">' . nl2br(Escaper::html($item['text']), false) . '</p>';
            }
            $out .= '<li class="k-tl-item">' . $dot . '<div class="k-tl-body">' . $body . '</div></li>';
        }
        return '<ol class="k-timeline k-timeline-' . Escaper::attr($props['layout']) . ' k-timeline-' . Escaper::attr($props['style']) . '">' . $out . '</ol>';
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
        return ['items.*.date' => 'text', 'items.*.title' => 'text', 'items.*.text' => 'text'];
    }
}
