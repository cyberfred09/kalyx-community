<?php
declare(strict_types=1);

namespace Kalyx\Domain\Theme;

defined('KALYX_ENTRY') || exit;

/**
 * Temas incluidos (v4, V4-b; R3): el «Clásico» (el aspecto de siempre) y los 8 del diseño. Son
 * código, no filas de la BD: se pueden mejorar en cada versión. Un tema personalizado guarda sus
 * fichas completas en site_themes y recuerda de cuál partió (base).
 */
final class ThemeCatalog
{
    public const DEFAULT = 'classic';

    /** clave => [nombre, descripción, fichas parciales (el resto, ThemeTokens::defaults())] */
    private const THEMES = [
        'classic' => [/* @t */ 'Clásico', /* @t */ 'El aspecto de siempre de KALYX: blanco, azul y esquinas suaves.', []],
        'minimal' => [/* @t */ 'Minimal', /* @t */ 'Blanco y negro, esquinas rectas y mucho aire. Con modo oscuro.', [
            'colors' => ['bg' => '#ffffff', 'surface' => '#ffffff', 'text' => '#111111', 'muted' => '#5f5f5f', 'accent' => '#111111', 'accent_ink' => '#ffffff', 'accent_2' => '#6b6b6b', 'line' => '#e6e6e6'],
            'dark' => ['enabled' => true, 'bg' => '#0d0d0d', 'surface' => '#161616', 'text' => '#f2f2f2', 'muted' => '#a3a3a3', 'accent' => '#f2f2f2', 'accent_ink' => '#0d0d0d', 'line' => '#2a2a2a'],
            'shape' => ['radius_button' => 0, 'radius_card' => 0, 'radius_image' => 0, 'radius_input' => 0, 'border_width' => 1, 'shadow' => 'none'],
            'type' => ['font_body' => 'inter', 'font_headings' => 'inter', 'font_size' => 16, 'heading_weight' => 600],
            'button' => ['style' => 'solid', 'case' => 'upper'],
            'header' => ['sticky' => true, 'style' => 'solid'],
        ]],
        'corporate' => [/* @t */ 'Corporativo', /* @t */ 'Azul profundo, tarjetas con sombra suave y esquinas redondeadas. Con modo oscuro.', [
            'colors' => ['bg' => '#f8fafc', 'surface' => '#ffffff', 'text' => '#0f172a', 'muted' => '#475569', 'accent' => '#1d4ed8', 'accent_ink' => '#ffffff', 'accent_2' => '#0ea5e9', 'line' => '#e2e8f0'],
            'dark' => ['enabled' => true, 'bg' => '#0b1220', 'surface' => '#111a2e', 'text' => '#e2e8f0', 'muted' => '#94a3b8', 'accent' => '#60a5fa', 'accent_ink' => '#0b1220', 'line' => '#1e293b'],
            'shape' => ['radius_button' => 8, 'radius_card' => 12, 'radius_image' => 8, 'radius_input' => 8, 'border_width' => 1, 'shadow' => 'soft'],
            'type' => ['font_body' => 'roboto', 'font_headings' => 'montserrat', 'font_size' => 16, 'heading_weight' => 700],
            'header' => ['sticky' => true, 'style' => 'solid'],
        ]],
        'studio' => [/* @t */ 'Estudio', /* @t */ 'Oscuro y con mucho contraste: fondo negro, acento amarillo y títulos en mayúsculas.', [
            'colors' => ['bg' => '#0b0b0f', 'surface' => '#16161d', 'text' => '#f4f4f5', 'muted' => '#a1a1aa', 'accent' => '#facc15', 'accent_ink' => '#111111', 'accent_2' => '#f97316', 'line' => '#27272a'],
            'shape' => ['radius_button' => 4, 'radius_card' => 4, 'radius_image' => 4, 'radius_input' => 4, 'border_width' => 1, 'shadow' => 'strong'],
            'type' => ['font_body' => 'inter', 'font_headings' => 'montserrat', 'font_size' => 16, 'heading_weight' => 800, 'heading_case' => 'upper'],
            'button' => ['style' => 'solid', 'case' => 'upper'],
            'background' => ['kind' => 'color', 'from' => '#0b0b0f', 'to' => '#16161d', 'angle' => 180],
            'header' => ['sticky' => true, 'style' => 'solid'],
        ]],
        'boutique' => [/* @t */ 'Boutique', /* @t */ 'Tonos cálidos, botones en píldora y esquinas muy redondeadas. Serif elegante en los títulos.', [
            'colors' => ['bg' => '#fbf7f2', 'surface' => '#ffffff', 'text' => '#3b2f2f', 'muted' => '#7a6a60', 'accent' => '#9d4b3a', 'accent_ink' => '#ffffff', 'accent_2' => '#d6a77a', 'line' => '#ecdfd2'],
            'shape' => ['radius_button' => 999, 'radius_card' => 20, 'radius_image' => 20, 'radius_input' => 999, 'border_width' => 1, 'shadow' => 'soft'],
            'type' => ['font_body' => 'lato', 'font_headings' => 'playfair', 'font_size' => 17, 'heading_weight' => 600],
            'button' => ['style' => 'solid'],
            'header' => ['sticky' => true, 'style' => 'glass'],
        ]],
        'tech' => [/* @t */ 'Tech', /* @t */ 'Fondo oscuro con un degradado de luz, acentos cian y violeta, y sombras marcadas.', [
            'colors' => ['bg' => '#0b1020', 'surface' => '#121a33', 'text' => '#e2e8f0', 'muted' => '#94a3b8', 'accent' => '#22d3ee', 'accent_ink' => '#0b1020', 'accent_2' => '#a855f7', 'line' => '#1f2a48'],
            'shape' => ['radius_button' => 12, 'radius_card' => 16, 'radius_image' => 12, 'radius_input' => 10, 'border_width' => 1, 'shadow' => 'strong'],
            'type' => ['font_body' => 'inter', 'font_headings' => 'inter', 'font_size' => 16, 'heading_weight' => 800],
            'button' => ['style' => 'solid'],
            'background' => ['kind' => 'radial', 'from' => '#1e1b4b', 'to' => '#0b1020', 'angle' => 180],
            'header' => ['sticky' => true, 'style' => 'glass'],
        ]],
        'editorial' => [/* @t */ 'Editorial', /* @t */ 'Como una revista: papel, serif para leer, esquinas rectas y botones con borde.', [
            'colors' => ['bg' => '#fffdf8', 'surface' => '#fffdf8', 'text' => '#1a1a1a', 'muted' => '#5c5c5c', 'accent' => '#b91c1c', 'accent_ink' => '#ffffff', 'accent_2' => '#1a1a1a', 'line' => '#e7e2d8'],
            'shape' => ['radius_button' => 0, 'radius_card' => 0, 'radius_image' => 0, 'radius_input' => 0, 'border_width' => 1, 'shadow' => 'none'],
            'type' => ['font_body' => 'lora', 'font_headings' => 'playfair', 'font_size' => 18, 'heading_weight' => 700],
            'button' => ['style' => 'outline', 'case' => 'upper'],
        ]],
        'nature' => [/* @t */ 'Naturaleza', /* @t */ 'Verdes suaves, un degradado sutil de fondo y formas redondeadas.', [
            'colors' => ['bg' => '#f4f7f1', 'surface' => '#ffffff', 'text' => '#1f2d1f', 'muted' => '#56664f', 'accent' => '#2f6b33', 'accent_ink' => '#ffffff', 'accent_2' => '#a3b18a', 'line' => '#dde5d5'],
            'shape' => ['radius_button' => 16, 'radius_card' => 20, 'radius_image' => 16, 'radius_input' => 12, 'border_width' => 1, 'shadow' => 'soft'],
            'type' => ['font_body' => 'open_sans', 'font_headings' => 'lora', 'font_size' => 17, 'heading_weight' => 700],
            'button' => ['style' => 'solid'],
            'background' => ['kind' => 'linear', 'from' => '#f4f7f1', 'to' => '#e6eedd', 'angle' => 180],
        ]],
        'restaurant' => [/* @t */ 'Restaurante', /* @t */ 'Cálido y acogedor: crema, terracota y dorado, con títulos serif.', [
            'colors' => ['bg' => '#fff8f0', 'surface' => '#ffffff', 'text' => '#2b1d14', 'muted' => '#6e5847', 'accent' => '#a63d24', 'accent_ink' => '#ffffff', 'accent_2' => '#e9b44c', 'line' => '#f0e2d0'],
            'shape' => ['radius_button' => 8, 'radius_card' => 12, 'radius_image' => 12, 'radius_input' => 8, 'border_width' => 1, 'shadow' => 'soft'],
            'type' => ['font_body' => 'lato', 'font_headings' => 'playfair', 'font_size' => 17, 'heading_weight' => 700],
            'button' => ['style' => 'solid', 'case' => 'upper'],
        ]],
    ];

    public static function exists(string $key): bool
    {
        return isset(self::THEMES[$key]);
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::THEMES);
    }

    /** @return array{key: string, name: string, description: string, tokens: array<string, mixed>} */
    public static function get(string $key): array
    {
        [$name, $description, $tokens] = self::THEMES[$key] ?? self::THEMES[self::DEFAULT];
        return ['key' => isset(self::THEMES[$key]) ? $key : self::DEFAULT, 'name' => t($name), 'description' => t($description), 'tokens' => ThemeTokens::validate($tokens)];
    }

    /** @return list<array{key: string, name: string, description: string, tokens: array<string, mixed>}> */
    public static function all(): array
    {
        return array_map(self::get(...), self::keys());
    }
}
