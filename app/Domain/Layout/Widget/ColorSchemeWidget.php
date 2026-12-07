<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Theme\ThemeService;

defined('KALYX_ENTRY') || exit;

/**
 * Widget «Claro / oscuro» (v4, V4-b2): el visitante elige claro, oscuro o el de su sistema.
 *
 * - Solo aparece si el tema activo tiene modo oscuro (si no, el botón no haría nada).
 * - scheme.js guarda la elección en la cookie kalyx_scheme (preferencia de aspecto, sin datos
 *   personales) y pone data-scheme en <html>; el servidor la lee (ThemeService::scheme) y pinta
 *   la página ya en ese modo, sin parpadeo. Sin la cookie manda el sistema del visitante.
 * - Sin JavaScript no se muestra (atributo hidden): el sitio sigue al sistema.
 */
final class ColorSchemeWidget implements WidgetInterface
{
    private const ICONS = [
        'light' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
        'dark' => '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>',
        'system' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
    ];

    public function __construct(private readonly ThemeService $themes)
    {
    }

    public function name(): string
    {
        return 'color_scheme';
    }

    public function label(): string
    {
        return t('Claro / oscuro');
    }

    public function schema(): array
    {
        return [
            'display' => ['type' => 'enum', 'label' => t('Presentación'), 'values' => ['buttons', 'icon'], 'default' => 'buttons'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        if (!$this->themes->hasDark()) {
            return $context->editor
                ? '<div class="k-image-empty">' . Escaper::html(t('El selector aparece cuando el tema del sitio tiene modo oscuro (Diseño → Tema).')) . '</div>'
                : '';
        }
        $labels = ['light' => t('Claro'), 'dark' => t('Oscuro'), 'system' => t('Sistema')];
        $icon = $props['display'] === 'icon';
        // En el editor se ve siempre (allí no corre scheme.js).
        $attrs = ' data-k-scheme data-path="' . Escaper::attr(rtrim($context->basePath, '/') . '/') . '"' . ($context->editor ? '' : ' hidden');
        if ($icon) {
            $svgs = '';
            foreach (self::ICONS as $mode => $paths) {
                $svgs .= '<svg class="k-scheme-ico k-scheme-ico-' . $mode . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $paths . '</svg>';
            }
            $data = '';
            foreach ($labels as $mode => $label) {
                $data .= ' data-label-' . $mode . '="' . Escaper::attr(t('Modo de color: {modo}. Pulsa para cambiarlo.', ['modo' => $label])) . '"';
            }
            return '<div class="k-scheme k-scheme-icon"' . $attrs . $data . '>'
                . '<button type="button" class="k-scheme-btn" data-scheme-cycle aria-label="' . Escaper::attr(t('Modo de color')) . '">' . $svgs . '</button></div>';
        }
        $buttons = '';
        foreach ($labels as $mode => $label) {
            $buttons .= '<button type="button" class="k-scheme-btn" data-scheme="' . $mode . '" aria-pressed="' . ($mode === 'system' ? 'true' : 'false') . '">' . Escaper::html($label) . '</button>';
        }
        return '<div class="k-scheme k-scheme-buttons" role="group" aria-label="' . Escaper::attr(t('Modo de color')) . '"' . $attrs . '>' . $buttons . '</div>';
    }

    public function declarations(array $props): array
    {
        return [];
    }

    public function styleGroups(): array
    {
        return ['spacing', 'position', 'layer'];
    }

    public function assets(): array
    {
        return ['js' => ['assets/js/site/scheme.js']];
    }
}
