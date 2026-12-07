<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Tabla de datos semántica (L3c): <table> con <caption>, encabezados <th scope> y desplazamiento
 * horizontal accesible en pantallas estrechas. Distinta de la «tabla» del editor (una rejilla de
 * contenedores para maquetar): esta es para datos.
 */
final class TableWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'table';
    }

    public function label(): string
    {
        return t('Tabla de datos');
    }

    public function schema(): array
    {
        return [
            'cells' => ['type' => 'grid', 'label' => t('Celdas'), 'max_rows' => 60, 'max_cols' => 12, 'max' => 500,
                'default' => [[t('Producto'), t('Precio'), t('Stock')], [t('Ejemplo A'), '10 €', '25'], [t('Ejemplo B'), '12 €', '8']]],
            'caption' => ['type' => 'string', 'label' => t('Título de la tabla'), 'max' => 200, 'default' => ''],
            'header_row' => ['type' => 'bool', 'label' => t('Primera fila como encabezado'), 'default' => true],
            'header_col' => ['type' => 'bool', 'label' => t('Primera columna como encabezado'), 'default' => false],
            'striped' => ['type' => 'bool', 'label' => t('Filas alternas sombreadas'), 'default' => true],
            'borders' => ['type' => 'enum', 'label' => t('Bordes'), 'values' => ['rows', 'all', 'none'], 'default' => 'rows'],
            'compact' => ['type' => 'bool', 'label' => t('Compacta'), 'default' => false],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $rows = $props['cells'];
        $html = '';
        if ($props['caption'] !== '') {
            $html .= '<caption>' . Escaper::html($props['caption']) . '</caption>';
        }
        $body = $rows;
        if ($props['header_row'] && $rows !== []) {
            $head = array_shift($body);
            $html .= '<thead><tr>' . implode('', array_map(static fn (string $c): string => '<th scope="col">' . Escaper::html($c) . '</th>', $head)) . '</tr></thead>';
        }
        $html .= '<tbody>';
        foreach ($body as $row) {
            $html .= '<tr>';
            foreach ($row as $i => $cell) {
                $html .= $i === 0 && $props['header_col'] ? '<th scope="row">' . Escaper::html($cell) . '</th>' : '<td>' . Escaper::html($cell) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody>';
        $classes = 'k-table k-table-borders-' . $props['borders'] . ($props['striped'] ? ' k-table-striped' : '') . ($props['compact'] ? ' k-table-compact' : '');
        $label = $props['caption'] !== '' ? $props['caption'] : t('Tabla');
        // Contenedor desplazable con foco y nombre: en móvil la tabla se recorre con el teclado o el dedo.
        return '<div class="k-table-wrap" role="region" tabindex="0" aria-label="' . Escaper::attr($label) . '"><table class="' . $classes . '">' . $html . '</table></div>';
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
        return ['caption' => 'text', 'cells.*.*' => 'text'];
    }
}
