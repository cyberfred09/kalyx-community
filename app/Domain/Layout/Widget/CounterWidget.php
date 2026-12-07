<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Contador animado (V4-c1): cifras que cuentan desde 0 al entrar en pantalla (counter.js). El
 * servidor pinta ya la cifra final: sin JavaScript, o con «menos movimiento», se ve tal cual.
 */
final class CounterWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'counter';
    }

    public function label(): string
    {
        return t('Contador animado');
    }

    public function schema(): array
    {
        return [
            'items' => ['type' => 'list', 'label' => t('Cifras'), 'max' => 6, 'default' => [
                ['value' => 250, 'prefix' => '', 'suffix' => '+', 'label' => t('Clientes')],
                ['value' => 12, 'prefix' => '', 'suffix' => '', 'label' => t('Años de experiencia')],
                ['value' => 98, 'prefix' => '', 'suffix' => ' %', 'label' => t('Satisfacción')],
            ], 'item' => [
                'value' => ['type' => 'number', 'label' => t('Cifra'), 'min' => 0, 'max' => 999999999, 'default' => 100],
                'prefix' => ['type' => 'string', 'label' => t('Antes (p. ej. «€»)'), 'max' => 8, 'default' => ''],
                'suffix' => ['type' => 'string', 'label' => t('Después (p. ej. «+» o «%»)'), 'max' => 12, 'default' => ''],
                'label' => ['type' => 'string', 'label' => t('Texto debajo'), 'max' => 80, 'default' => ''],
            ]],
            'duration' => ['type' => 'int', 'label' => t('Duración del recuento (ms)'), 'min' => 300, 'max' => 6000, 'default' => 1800],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $out = '';
        foreach ($props['items'] as $item) {
            $value = (float) $item['value'];
            // Hasta 2 decimales; separadores del idioma de la página (counter.js usa Intl con el mismo idioma).
            $fraction = rtrim(substr(sprintf('%.2F', $value), -2), '0');
            $decimals = strlen($fraction);
            $en = str_starts_with(\Kalyx\Core\I18n\Translator::current()->locale(), 'en');
            $shown = number_format($value, $decimals, $en ? '.' : ',', $en ? ',' : '.');
            $affix = static fn (string $s): string => $s === '' ? '' : '<span class="k-counter-affix">' . Escaper::html($s) . '</span>';
            $out .= '<li class="k-counter-item"><span class="k-counter-num">' . $affix((string) $item['prefix'])
                . '<span data-k-count="' . Escaper::attr((string) $value) . '" data-k-dec="' . $decimals . '">' . $shown . '</span>'
                . $affix((string) $item['suffix']) . '</span>'
                . (($item['label'] ?? '') !== '' ? '<span class="k-counter-label">' . Escaper::html($item['label']) . '</span>' : '') . '</li>';
        }
        return $out === '' ? '' : '<ul class="k-counter" data-k-counter data-k-dur="' . (int) $props['duration'] . '">' . $out . '</ul>';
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
        return ['js' => ['assets/js/site/counter.js']];
    }

    public function translatable(): array
    {
        return ['items.*.label' => 'text', 'items.*.prefix' => 'text', 'items.*.suffix' => 'text'];
    }
}
