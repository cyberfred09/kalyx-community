<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\Icons;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Tarjetas (V4-c1): características o servicios con icono, título, texto y enlace. Bordes,
 * esquinas, sombra y colores del tema; en móvil, una columna.
 */
final class CardsWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'cards';
    }

    public function label(): string
    {
        return t('Tarjetas');
    }

    public function schema(): array
    {
        $icons = ['' => t('Sin icono')] + Icons::labels();
        return [
            'items' => ['type' => 'list', 'label' => t('Tarjetas'), 'max' => 12, 'default' => [
                ['icon' => 'bolt', 'title' => t('Rápido'), 'text' => t('Describe aquí una ventaja o un servicio.'), 'link_label' => ''],
                ['icon' => 'shield', 'title' => t('Seguro'), 'text' => t('Describe aquí una ventaja o un servicio.'), 'link_label' => ''],
                ['icon' => 'heart', 'title' => t('Cercano'), 'text' => t('Describe aquí una ventaja o un servicio.'), 'link_label' => ''],
            ], 'item' => [
                'icon' => ['type' => 'enum', 'label' => t('Icono'), 'values' => array_keys($icons), 'labels' => $icons, 'default' => ''],
                'title' => ['type' => 'string', 'label' => t('Título'), 'max' => 120, 'default' => ''],
                'text' => ['type' => 'string', 'label' => t('Texto'), 'max' => 600, 'multiline' => true, 'default' => ''],
                'link_label' => ['type' => 'string', 'label' => t('Enlace: texto'), 'max' => 60, 'default' => ''],
                'link' => ['type' => 'url', 'label' => t('Enlace: dirección')],
            ]],
            'columns' => ['type' => 'int', 'label' => t('Columnas (escritorio)'), 'min' => 1, 'max' => 4, 'default' => 3],
            'style' => ['type' => 'enum', 'label' => t('Aspecto'), 'values' => ['card', 'plain'], 'labels' => ['card' => t('Tarjeta (fondo, borde y sombra del tema)'), 'plain' => t('Sin caja')], 'default' => 'card'],
            'align' => ['type' => 'enum', 'label' => t('Alineación'), 'values' => ['left', 'center'], 'default' => 'left'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        if ($props['items'] === []) {
            return $context->editor ? '<div class="k-image-empty">' . Escaper::html(t('Añade tarjetas en el panel de la derecha.')) . '</div>' : '';
        }
        $out = '';
        foreach ($props['items'] as $item) {
            $icon = ($item['icon'] ?? '') !== '' ? '<span class="k-icon-box k-icon-circle k-icon-accent">' . Icons::svg((string) $item['icon']) . '</span>' : '';
            $title = ($item['title'] ?? '') !== '' ? '<h3 class="k-card-title">' . Escaper::html($item['title']) . '</h3>' : '';
            $text = ($item['text'] ?? '') !== '' ? '<p class="k-card-text">' . nl2br(Escaper::html($item['text'])) . '</p>' : '';
            $link = ($item['link_label'] ?? '') !== '' && ($item['link'] ?? '') !== ''
                ? '<a class="k-card-link" href="' . WidgetHtml::href((string) $item['link'], $context) . '">' . Escaper::html($item['link_label']) . ' <span aria-hidden="true">→</span></a>' : '';
            $out .= '<li class="k-card">' . $icon . $title . $text . $link . '</li>';
        }
        return '<ul class="k-cards k-cards-' . Escaper::attr($props['style']) . ' k-cards-' . Escaper::attr($props['align']) . '">' . $out . '</ul>';
    }

    public function declarations(array $props): array
    {
        return ['--k-cols' => (string) (int) $props['columns']];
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
        return ['items.*.title' => 'text', 'items.*.text' => 'text', 'items.*.link_label' => 'text'];
    }
}
