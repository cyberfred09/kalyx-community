<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Llamada a la acción (V4-c1): caja con título, texto y uno o dos botones. Fondo del acento, de
 * las tarjetas o con el degradado de los acentos del tema; centrada o dividida.
 */
final class CallToActionWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'cta';
    }

    public function label(): string
    {
        return t('Llamada a la acción');
    }

    public function schema(): array
    {
        return [
            'heading' => ['type' => 'string', 'label' => t('Título'), 'max' => 160, 'default' => t('¿Empezamos?'), 'inline' => true],
            'text' => ['type' => 'string', 'label' => t('Texto'), 'max' => 400, 'multiline' => true, 'default' => t('Cuéntanos qué necesitas y te respondemos enseguida.')],
            'primary_label' => ['type' => 'string', 'label' => t('Botón principal: texto'), 'max' => 60, 'default' => t('Contactar')],
            'primary_url' => ['type' => 'url', 'label' => t('Botón principal: enlace'), 'default' => '/contacto'],
            'secondary_label' => ['type' => 'string', 'label' => t('Segundo botón: texto (opcional)'), 'max' => 60, 'default' => ''],
            'secondary_url' => ['type' => 'url', 'label' => t('Segundo botón: enlace')],
            'layout' => ['type' => 'enum', 'label' => t('Disposición'), 'values' => ['center', 'split'], 'labels' => ['center' => t('Centrada'), 'split' => t('Texto a la izquierda y botones a la derecha')], 'default' => 'center'],
            'tone' => ['type' => 'enum', 'label' => t('Fondo'), 'values' => ['accent', 'gradient', 'surface'], 'labels' => ['accent' => t('Color de acento'), 'gradient' => t('Degradado de los acentos'), 'surface' => t('Color de las tarjetas')], 'default' => 'accent'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $heading = $props['heading'] !== '' ? '<h2 class="k-cta-title"' . ($context->editor ? ' data-k-prop="heading"' : '') . '>' . Escaper::html($props['heading']) . '</h2>' : '';
        $text = $props['text'] !== '' ? '<p class="k-cta-text">' . nl2br(Escaper::html($props['text'])) . '</p>' : '';
        $buttons = WidgetHtml::button((string) $props['primary_label'], $props['primary_url'] ?? null, 'primary', $context)
            . WidgetHtml::button((string) $props['secondary_label'], $props['secondary_url'] ?? null, 'secondary', $context);
        return '<div class="k-cta k-cta-' . Escaper::attr($props['layout']) . ' k-cta-' . Escaper::attr($props['tone']) . '">'
            . '<div class="k-cta-copy">' . $heading . $text . '</div>'
            . ($buttons !== '' ? '<div class="k-cta-actions">' . $buttons . '</div>' : '') . '</div>';
    }

    public function declarations(array $props): array
    {
        return [];
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'position', 'typography', 'layer'];
    }

    public function assets(): array
    {
        return [];
    }

    public function translatable(): array
    {
        return ['heading' => 'text', 'text' => 'text', 'primary_label' => 'text', 'secondary_label' => 'text'];
    }
}
