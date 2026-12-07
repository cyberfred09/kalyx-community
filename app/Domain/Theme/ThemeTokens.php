<?php
declare(strict_types=1);

namespace Kalyx\Domain\Theme;

use Kalyx\Domain\Layout\Fonts;

defined('KALYX_ENTRY') || exit;

/**
 * Fichas de diseño de un tema (v4, V4-b; diseño B2). Lista cerrada: colores en #rrggbb, números
 * con su rango y valores de una lista. Nada de CSS libre: ThemeCss solo combina estos valores.
 * Lo que falta toma el valor del tema «Clásico» (el aspecto de site.css).
 */
final class ThemeTokens
{
    public const COLORS = ['bg', 'surface', 'text', 'muted', 'accent', 'accent_ink', 'accent_2', 'line'];
    public const DARK_COLORS = ['bg', 'surface', 'text', 'muted', 'accent', 'accent_ink', 'line'];
    /** Radios en px; 999 = píldora (solo botones y campos). */
    public const RADII = [0, 2, 4, 6, 8, 10, 12, 16, 20, 24, 32];
    public const PILL = 999;
    public const SHADOWS = ['none', 'soft', 'strong'];
    public const BUTTON_STYLES = ['solid', 'outline', 'soft'];
    public const CASES = ['none', 'upper'];
    public const WEIGHTS = [400, 500, 600, 700, 800];
    public const BACKGROUNDS = ['color', 'linear', 'radial'];
    /** Fondo de la cabecera (V4-b2): «glass» = translúcido con desenfoque. */
    public const HEADER_STYLES = ['plain', 'solid', 'glass'];

    /** @return array<string, mixed> el aspecto de site.css */
    public static function defaults(): array
    {
        return [
            'colors' => ['bg' => '#ffffff', 'surface' => '#ffffff', 'text' => '#1f2937', 'muted' => '#6b7280', 'accent' => '#2563eb',
                'accent_ink' => '#ffffff', 'accent_2' => '#7c3aed', 'line' => '#e5e7eb'],
            'dark' => ['enabled' => false, 'bg' => '#0f172a', 'surface' => '#111827', 'text' => '#e5e7eb', 'muted' => '#9ca3af',
                'accent' => '#60a5fa', 'accent_ink' => '#0f172a', 'line' => '#1f2937'],
            'shape' => ['radius_button' => 6, 'radius_card' => 8, 'radius_image' => 0, 'radius_input' => 6, 'border_width' => 1, 'shadow' => 'none'],
            'type' => ['font_body' => '', 'font_headings' => '', 'font_size' => 16, 'heading_weight' => 700, 'heading_case' => 'none'],
            'button' => ['style' => 'solid', 'case' => 'none'],
            'background' => ['kind' => 'color', 'from' => '#ffffff', 'to' => '#f3f4f6', 'angle' => 180],
            'header' => ['sticky' => false, 'style' => 'plain'],
        ];
    }

    /**
     * Normaliza y valida (lo que no llega toma el valor por defecto; lo que sobra se ignora).
     *
     * @param array<mixed> $in
     * @return array<string, mixed>
     * @throws ThemeException
     */
    public static function validate(array $in): array
    {
        $d = self::defaults();
        $errors = [];
        $out = $d;
        $group = static fn (string $g): array => is_array($in[$g] ?? null) ? $in[$g] : [];

        foreach (self::COLORS as $k) {
            $out['colors'][$k] = self::color($group('colors')[$k] ?? $d['colors'][$k], t('Color'), $errors);
        }
        $dark = $group('dark');
        $out['dark']['enabled'] = self::bool($dark['enabled'] ?? false);
        foreach (self::DARK_COLORS as $k) {
            $out['dark'][$k] = self::color($dark[$k] ?? $d['dark'][$k], t('Color del modo oscuro'), $errors);
        }

        $shape = $group('shape');
        foreach (['radius_button' => true, 'radius_card' => false, 'radius_image' => false, 'radius_input' => true] as $k => $pill) {
            $v = self::int($shape[$k] ?? $d['shape'][$k]);
            if ($v === null || !(in_array($v, self::RADII, true) || ($pill && $v === self::PILL))) {
                $errors[] = t('Radio no válido.');
                $v = $d['shape'][$k];
            }
            $out['shape'][$k] = $v;
        }
        $out['shape']['border_width'] = self::range($shape['border_width'] ?? 1, 0, 3, t('Grosor del borde'), $errors);
        $out['shape']['shadow'] = self::oneOf($shape['shadow'] ?? 'none', self::SHADOWS, t('Sombra'), $errors);

        $type = $group('type');
        foreach (['font_body', 'font_headings'] as $k) {
            $v = $type[$k] ?? '';
            $v = is_string($v) ? $v : '';
            if ($v !== '' && !Fonts::exists($v)) {
                $errors[] = t('La fuente elegida no está disponible.');
                $v = '';
            }
            $out['type'][$k] = $v;
        }
        $out['type']['font_size'] = self::range($type['font_size'] ?? 16, 14, 20, t('Tamaño del texto'), $errors);
        $w = self::int($type['heading_weight'] ?? 700);
        if ($w === null || !in_array($w, self::WEIGHTS, true)) {
            $errors[] = t('Grosor de los títulos no válido.');
            $w = 700;
        }
        $out['type']['heading_weight'] = $w;
        $out['type']['heading_case'] = self::oneOf($type['heading_case'] ?? 'none', self::CASES, t('Mayúsculas en los títulos'), $errors);

        $button = $group('button');
        $out['button']['style'] = self::oneOf($button['style'] ?? 'solid', self::BUTTON_STYLES, t('Estilo de los botones'), $errors);
        $out['button']['case'] = self::oneOf($button['case'] ?? 'none', self::CASES, t('Mayúsculas en los botones'), $errors);

        $bg = $group('background');
        $out['background']['kind'] = self::oneOf($bg['kind'] ?? 'color', self::BACKGROUNDS, t('Fondo'), $errors);
        $out['background']['from'] = self::color($bg['from'] ?? $d['background']['from'], t('Color del degradado'), $errors);
        $out['background']['to'] = self::color($bg['to'] ?? $d['background']['to'], t('Color del degradado'), $errors);
        $out['background']['angle'] = self::range($bg['angle'] ?? 180, 0, 360, t('Ángulo del degradado'), $errors);

        $header = $group('header');
        $out['header']['sticky'] = self::bool($header['sticky'] ?? false);
        $out['header']['style'] = self::oneOf($header['style'] ?? 'plain', self::HEADER_STYLES, t('Fondo de la cabecera'), $errors);
        if ($errors !== []) {
            throw new ThemeException(array_values(array_unique($errors)));
        }
        return $out;
    }

    /**
     * Fichas desde un formulario plano (name="colors[bg]"…): las casillas sin marcar no llegan.
     *
     * @param array<mixed> $input
     * @return array<string, mixed>
     */
    public static function fromForm(array $input): array
    {
        $in = [];
        foreach (array_keys(self::defaults()) as $g) {
            $in[$g] = is_array($input[$g] ?? null) ? $input[$g] : [];
        }
        $in['dark']['enabled'] = ($in['dark']['enabled'] ?? '') === '1';
        $in['header']['sticky'] = ($in['header']['sticky'] ?? '') === '1';
        return self::validate($in);
    }

    /** @param list<string> $errors */
    private static function color(mixed $v, string $label, array &$errors): string
    {
        if (is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/D', $v)) {
            return strtolower($v);
        }
        $errors[] = t('{campo}: usa un color #rrggbb.', ['campo' => $label]);
        return '#000000';
    }

    /**
     * @param list<string|int> $allowed
     * @param list<string> $errors
     */
    private static function oneOf(mixed $v, array $allowed, string $label, array &$errors): string
    {
        if (is_string($v) && in_array($v, $allowed, true)) {
            return $v;
        }
        $errors[] = t('{campo}: valor no válido.', ['campo' => $label]);
        return (string) $allowed[0];
    }

    /** @param list<string> $errors */
    private static function range(mixed $v, int $min, int $max, string $label, array &$errors): int
    {
        $i = self::int($v);
        if ($i === null || $i < $min || $i > $max) {
            $errors[] = t('{campo}: entre {min} y {max}.', ['campo' => $label, 'min' => $min, 'max' => $max]);
            return $min;
        }
        return $i;
    }

    private static function int(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        return is_string($v) && preg_match('/^-?\d{1,4}$/D', $v) ? (int) $v : null;
    }

    private static function bool(mixed $v): bool
    {
        return $v === true || $v === '1' || $v === 1;
    }
}
