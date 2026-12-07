<?php
declare(strict_types=1);

namespace Kalyx\Domain\Theme;

defined('KALYX_ENTRY') || exit;

/**
 * Fichas de un tema → variables CSS (v4, V4-b). Las fichas ya vienen validadas por ThemeTokens
 * (colores #rrggbb, números con rango y valores de una lista), así que aquí solo se combinan en
 * valores fijos. Las fuentes no van aquí: ThemeService las pone en la tipografía del sitio y las
 * pinta PageRenderer (con sus @font-face). site.css y los widgets usan estas variables con el valor del tema «Clásico» como
 * respaldo: sin tema activo, el sitio se ve como siempre. La vista previa del editor recibe el
 * mismo mapa (variables()) y lo aplica con CSSOM, sin estilos en línea.
 */
final class ThemeCss
{
    private const SHADOWS = [
        'none' => 'none',
        'soft' => '0 1px 2px rgb(15 23 42 / .06), 0 4px 14px rgb(15 23 42 / .08)',
        'strong' => '0 4px 10px rgb(15 23 42 / .12), 0 18px 40px rgb(15 23 42 / .18)',
    ];

    /**
     * @param array<string, mixed> $t fichas validadas
     * @return array{light: array<string, string>, dark: array<string, string>|null}
     */
    public static function variables(array $t): array
    {
        $c = $t['colors'];
        $light = self::palette($c['bg'], $c['surface'], $c['text'], $c['muted'], $c['accent'], $c['accent_ink'], $c['line'], $t['button']['style'])
            + ['--k-accent-2' => $c['accent_2']];
        $light += [
            '--k-radius-btn' => self::radius((int) $t['shape']['radius_button']),
            '--k-radius-card' => self::radius((int) $t['shape']['radius_card']),
            '--k-radius-img' => self::radius((int) $t['shape']['radius_image']),
            '--k-radius-input' => self::radius((int) $t['shape']['radius_input']),
            '--k-border-w' => (int) $t['shape']['border_width'] . 'px',
            '--k-shadow' => self::SHADOWS[$t['shape']['shadow']],
            '--k-font-size' => (int) $t['type']['font_size'] . 'px',
            '--k-head-weight' => (string) (int) $t['type']['heading_weight'],
            '--k-head-case' => $t['type']['heading_case'] === 'upper' ? 'uppercase' : 'none',
            '--k-head-spacing' => $t['type']['heading_case'] === 'upper' ? '.04em' : 'normal',
            '--k-btn-case' => $t['button']['case'] === 'upper' ? 'uppercase' : 'none',
            '--k-btn-spacing' => $t['button']['case'] === 'upper' ? '.06em' : 'normal',
            '--k-bg-image' => self::background($t['background']),
            // Portada de los banners sin imagen (V4-b2): degradado entre los dos acentos.
            '--k-hero-bg' => 'linear-gradient(135deg, ' . $c['accent'] . ', ' . $c['accent_2'] . ')',
            // Cabecera (V4-b2): fija al desplazarse y su fondo.
            '--k-header-pos' => $t['header']['sticky'] ? 'sticky' : 'static',
        ] + self::header($t['header']['style'], $c['surface']);
        $dark = null;
        if ($t['dark']['enabled'] === true) {
            $d = $t['dark'];
            $dark = self::palette($d['bg'], $d['surface'], $d['text'], $d['muted'], $d['accent'], $d['accent_ink'], $d['line'], $t['button']['style'])
                + ['--k-bg-image' => 'none'] + self::header($t['header']['style'], $d['surface']);
        }
        return ['light' => $light, 'dark' => $dark];
    }

    /** @param array<string, mixed> $t fichas validadas */
    public static function css(array $t): string
    {
        $v = self::variables($t);
        $css = ':root{' . self::declarations($v['light']) . ($v['dark'] !== null ? 'color-scheme:light dark;' : '') . '}';
        if ($v['dark'] !== null) {
            // El visitante puede fijar claro u oscuro (widget «Claro / oscuro», V4-b2): data-scheme en <html>.
            $dark = self::declarations($v['dark']) . 'color-scheme:dark;';
            $css .= '@media (prefers-color-scheme: dark){:root:not([data-scheme=light]){' . $dark . '}}'
                . ':root[data-scheme=dark]{' . $dark . '}:root[data-scheme=light]{color-scheme:light;}';
        }
        return $css;
    }

    /** @return array<string, string> */
    private static function palette(string $bg, string $surface, string $text, string $muted, string $accent, string $ink, string $line, string $button): array
    {
        [$btnBg, $btnInk, $btnBorder] = match ($button) {
            'outline' => ['transparent', $accent, $accent],
            'soft' => ['color-mix(in srgb, ' . $accent . ' 16%, transparent)', $text, 'transparent'],
            default => [$accent, $ink, $accent],
        };
        return [
            '--k-bg' => $bg, '--k-surface' => $surface, '--k-surface-alt' => 'color-mix(in srgb, ' . $text . ' 4%, ' . $surface . ')',
            '--k-text' => $text, '--k-muted' => $muted, '--k-accent' => $accent, '--k-accent-ink' => $ink, '--k-line' => $line,
            '--k-border' => $line, '--k-code-bg' => 'color-mix(in srgb, ' . $text . ' 7%, ' . $bg . ')',
            '--k-btn-bg' => $btnBg, '--k-btn-ink' => $btnInk, '--k-btn-border' => $btnBorder,
        ];
    }

    /** @return array<string, string> */
    private static function header(string $style, string $surface): array
    {
        return match ($style) {
            'solid' => ['--k-header-bg' => $surface, '--k-header-filter' => 'none'],
            'glass' => ['--k-header-bg' => 'color-mix(in srgb, ' . $surface . ' 72%, transparent)', '--k-header-filter' => 'saturate(1.6) blur(12px)'],
            default => ['--k-header-bg' => 'transparent', '--k-header-filter' => 'none'],
        };
    }

    private static function radius(int $px): string
    {
        return $px === ThemeTokens::PILL ? '999px' : $px . 'px';
    }

    /** @param array<string, mixed> $bg */
    private static function background(array $bg): string
    {
        return match ($bg['kind']) {
            'linear' => 'linear-gradient(' . (int) $bg['angle'] . 'deg, ' . $bg['from'] . ', ' . $bg['to'] . ')',
            'radial' => 'radial-gradient(circle at 50% 0%, ' . $bg['from'] . ', ' . $bg['to'] . ' 70%)',
            default => 'none',
        };
    }

    /** @param array<string, string> $vars */
    private static function declarations(array $vars): string
    {
        $out = '';
        foreach ($vars as $k => $v) {
            $out .= $k . ':' . $v . ';';
        }
        return $out;
    }
}
