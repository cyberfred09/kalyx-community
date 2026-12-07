<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\Icons;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Tabla de precios (V4-c2): hasta cuatro planes con precio, periodo, ventajas y botón; uno puede
 * ir destacado con su distintivo. Las ventajas van una por línea; las que empiezan por «-» se
 * muestran como no incluidas (tachadas y con texto para lectores de pantalla).
 */
final class PricingWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'pricing';
    }

    public function label(): string
    {
        return t('Tabla de precios');
    }

    public function schema(): array
    {
        return [
            'plans' => ['type' => 'list', 'label' => t('Planes'), 'max' => 4, 'default' => [
                ['name' => t('Básico'), 'price' => '9 €', 'period' => t('/mes'), 'description' => t('Para empezar.'),
                    'features' => implode("\n", [t('Primera ventaja'), t('Segunda ventaja'), '-' . t('Ventaja no incluida')]), 'button_label' => t('Elegir'), 'button_url' => '/contacto', 'featured' => false, 'badge' => ''],
                ['name' => t('Profesional'), 'price' => '29 €', 'period' => t('/mes'), 'description' => t('El más completo.'),
                    'features' => implode("\n", [t('Primera ventaja'), t('Segunda ventaja'), t('Tercera ventaja')]), 'button_label' => t('Elegir'), 'button_url' => '/contacto', 'featured' => true, 'badge' => t('Más popular')],
                ['name' => t('Empresa'), 'price' => t('A medida'), 'period' => '', 'description' => t('Para equipos grandes.'),
                    'features' => implode("\n", [t('Todo lo anterior'), t('Soporte prioritario')]), 'button_label' => t('Contactar'), 'button_url' => '/contacto', 'featured' => false, 'badge' => ''],
            ], 'item' => [
                'name' => ['type' => 'string', 'label' => t('Nombre del plan'), 'max' => 60, 'default' => ''],
                'price' => ['type' => 'string', 'label' => t('Precio (p. ej. «29 €»)'), 'max' => 30, 'default' => ''],
                'period' => ['type' => 'string', 'label' => t('Periodo (p. ej. «/mes»)'), 'max' => 30, 'default' => ''],
                'description' => ['type' => 'string', 'label' => t('Descripción'), 'max' => 200, 'default' => ''],
                'features' => ['type' => 'string', 'label' => t('Ventajas (una por línea; empieza por «-» si no está incluida)'), 'max' => 1500, 'multiline' => true, 'default' => ''],
                'button_label' => ['type' => 'string', 'label' => t('Botón: texto'), 'max' => 40, 'default' => ''],
                'button_url' => ['type' => 'url', 'label' => t('Botón: enlace')],
                'featured' => ['type' => 'bool', 'label' => t('Destacado'), 'default' => false],
                'badge' => ['type' => 'string', 'label' => t('Distintivo (p. ej. «Más popular»)'), 'max' => 30, 'default' => ''],
            ]],
            'align' => ['type' => 'enum', 'label' => t('Alineación'), 'values' => ['left', 'center'], 'default' => 'center'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        if ($props['plans'] === []) {
            return $context->editor ? '<div class="k-image-empty">' . Escaper::html(t('Añade planes en el panel de la derecha.')) . '</div>' : '';
        }
        $out = '';
        foreach ($props['plans'] as $plan) {
            $featured = !empty($plan['featured']);
            $html = ($plan['badge'] ?? '') !== '' ? '<span class="k-plan-badge">' . Escaper::html($plan['badge']) . '</span>' : '';
            if (($plan['name'] ?? '') !== '') {
                $html .= '<h3 class="k-plan-name">' . Escaper::html($plan['name']) . '</h3>';
            }
            if (($plan['price'] ?? '') !== '') {
                $html .= '<p class="k-plan-price"><span class="k-plan-amount">' . Escaper::html($plan['price']) . '</span>'
                    . (($plan['period'] ?? '') !== '' ? '<span class="k-plan-period">' . Escaper::html($plan['period']) . '</span>' : '') . '</p>';
            }
            if (($plan['description'] ?? '') !== '') {
                $html .= '<p class="k-plan-desc">' . Escaper::html($plan['description']) . '</p>';
            }
            $features = '';
            foreach (preg_split('/\R/u', (string) ($plan['features'] ?? '')) ?: [] as $line) {
                $line = trim($line);
                $excluded = str_starts_with($line, '-');
                $line = $excluded ? ltrim(substr($line, 1)) : $line;
                if ($line === '') {
                    continue;
                }
                $features .= $excluded
                    ? '<li class="is-out">' . Icons::svg('x') . '<span><span class="k-sr">' . Escaper::html(t('No incluido:')) . ' </span>' . Escaper::html($line) . '</span></li>'
                    : '<li class="is-in">' . Icons::svg('check') . '<span>' . Escaper::html($line) . '</span></li>';
            }
            if ($features !== '') {
                $html .= '<ul class="k-plan-features">' . $features . '</ul>';
            }
            $button = WidgetHtml::button((string) ($plan['button_label'] ?? ''), $plan['button_url'] ?? null, $featured ? 'primary' : 'secondary', $context);
            if ($button !== '') {
                $html .= '<div class="k-plan-action">' . $button . '</div>';
            }
            $out .= '<li class="k-plan' . ($featured ? ' is-featured' : '') . '">' . $html . '</li>';
        }
        return '<ul class="k-pricing k-pricing-' . Escaper::attr($props['align']) . '">' . $out . '</ul>';
    }

    public function declarations(array $props): array
    {
        return ['--k-cols' => (string) max(1, count($props['plans']))];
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
        return ['plans.*.name' => 'text', 'plans.*.price' => 'text', 'plans.*.period' => 'text', 'plans.*.description' => 'text',
            'plans.*.features' => 'text', 'plans.*.button_label' => 'text', 'plans.*.badge' => 'text'];
    }
}
