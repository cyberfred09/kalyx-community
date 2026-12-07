<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\I18n\Translator;
use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Reloj digital o analógico y cuenta atrás (L3c). El servidor pinta el estado inicial (la hora
 * del momento, las agujas con el atributo transform de SVG, la fecha de destino) y clock.js
 * lo mantiene al día. Sin JavaScript, la cuenta atrás muestra la fecha de destino.
 */
final class ClockWidget implements WidgetInterface
{
    public function name(): string
    {
        return 'clock';
    }

    public function label(): string
    {
        return t('Reloj / cuenta atrás');
    }

    public function schema(): array
    {
        return [
            'mode' => ['type' => 'enum', 'label' => t('Tipo'), 'values' => ['digital', 'analog', 'countdown'], 'default' => 'digital'],
            'timezone' => ['type' => 'timezone', 'label' => t('Zona horaria'), 'default' => date_default_timezone_get()],
            'label' => ['type' => 'string', 'label' => t('Texto encima (opcional)'), 'max' => 80, 'default' => ''],
            'hour12' => ['type' => 'bool', 'label' => t('Formato de 12 horas'), 'default' => false],
            'seconds' => ['type' => 'bool', 'label' => t('Mostrar segundos'), 'default' => true],
            'date' => ['type' => 'bool', 'label' => t('Mostrar la fecha'), 'default' => false],
            'target' => ['type' => 'datetime', 'label' => t('Cuenta atrás: hasta'), 'default' => (new \DateTimeImmutable('first day of january next year'))->format('Y-m-d\T00:00')],
            'done' => ['type' => 'string', 'label' => t('Cuenta atrás: texto al terminar'), 'max' => 120, 'default' => t('¡Ya está aquí!')],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $tz = new \DateTimeZone((string) $props['timezone']);
        $now = new \DateTimeImmutable('now', $tz);
        $data = ' data-k-clock data-mode="' . Escaper::attr($props['mode']) . '" data-tz="' . Escaper::attr($props['timezone']) . '"'
            . ' data-h12="' . ($props['hour12'] ? '1' : '0') . '" data-sec="' . ($props['seconds'] ? '1' : '0') . '" data-date="' . ($props['date'] ? '1' : '0') . '"';
        $label = $props['label'] !== '' ? '<span class="k-clock-label">' . Escaper::html($props['label']) . '</span>' : '';

        if ($props['mode'] === 'countdown') {
            $target = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', (string) $props['target'], $tz);
            $iso = $target->format(\DateTimeInterface::ATOM);
            $units = '';
            $left = max(0, $target->getTimestamp() - $now->getTimestamp());
            foreach (['d' => [t('días'), intdiv($left, 86400)], 'h' => [t('horas'), intdiv($left % 86400, 3600)], 'm' => [t('minutos'), intdiv($left % 3600, 60)], 's' => [t('segundos'), $left % 60]] as $key => [$name, $value]) {
                if ($key === 's' && !$props['seconds']) {
                    continue;
                }
                $units .= '<span class="k-clock-unit"><span class="k-clock-num" data-u="' . $key . '">' . str_pad((string) $value, 2, '0', STR_PAD_LEFT) . '</span><span class="k-clock-name">' . Escaper::html($name) . '</span></span>';
            }
            return '<div class="k-clock k-clock-countdown" role="timer" aria-live="off"' . $data . ' data-target="' . Escaper::attr($iso) . '" data-done="' . Escaper::attr($props['done']) . '">'
                . $label . '<span class="k-clock-units">' . $units . '</span>'
                . '<span class="k-clock-until">' . str_replace('{fecha}', '<time datetime="' . Escaper::attr($iso) . '">'
                    . Escaper::html(Translator::current()->date($target, 'datetime', $tz)) . '</time>', Escaper::html(t('hasta el {fecha}'))) . '</span></div>';
        }

        if ($props['mode'] === 'analog') {
            $h = (int) $now->format('G') % 12;
            $m = (int) $now->format('i');
            $s = (int) $now->format('s');
            $ticks = '';
            for ($i = 0; $i < 12; $i++) {
                $ticks .= '<line class="k-clock-tick" x1="50" y1="6" x2="50" y2="' . ($i % 3 === 0 ? 14 : 10) . '" transform="rotate(' . ($i * 30) . ' 50 50)"/>';
            }
            $hand = static fn (string $cls, float $deg, int $len): string => '<line class="k-clock-' . $cls . '" x1="50" y1="54" x2="50" y2="' . (50 - $len) . '" transform="rotate(' . round($deg, 2) . ' 50 50)"/>';
            $svg = '<svg class="k-clock-face" viewBox="0 0 100 100" role="img" aria-label="' . Escaper::attr(t('Reloj: {hora}', ['hora' => $now->format('H:i')])) . '">'
                . '<circle cx="50" cy="50" r="47"/>' . $ticks
                . $hand('hour', $h * 30 + $m * 0.5, 24) . $hand('minute', $m * 6 + $s * 0.1, 34)
                . ($props['seconds'] ? $hand('second', $s * 6, 38) : '') . '<circle class="k-clock-pin" cx="50" cy="50" r="2.5"/></svg>';
            return '<div class="k-clock k-clock-analog"' . $data . '>' . $label . $svg . '</div>';
        }

        $time = $now->format($props['hour12'] ? ($props['seconds'] ? 'g:i:s A' : 'g:i A') : ($props['seconds'] ? 'H:i:s' : 'H:i'));
        $date = $props['date'] ? '<span class="k-clock-date">' . Escaper::html(Translator::current()->date($now, 'date', $tz)) . '</span>' : '';
        return '<div class="k-clock k-clock-digital"' . $data . '>' . $label . '<time class="k-clock-time">' . $time . '</time>' . $date . '</div>';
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
        return ['js' => ['assets/js/site/clock.js']];
    }
}
