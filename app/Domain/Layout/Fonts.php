<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Catálogo cerrado de fuentes (ADR-0022).
 *
 * - Fuentes del sistema: solo una pila de familias, no se descarga nada.
 * - Fuentes libres alojadas en public/assets/fonts/ (OFL-1.1, subconjunto latino,
 *   licencias en public/assets/fonts/licenses/): se sirven desde el mismo origen, así
 *   que la CSP (font-src 'self') no cambia y no se envía nada a terceros.
 *
 * El AST solo guarda la clave ("inter"); la pila CSS y los @font-face salen de aquí.
 * Las pilas y los nombres de familia son identificadores CSS sin comillas (letras,
 * espacios, comas y guiones), compatibles con la gramática de CssCollector.
 */
final class Fonts
{
    public const CATEGORIES = ['system' => /* @t */ 'Del sistema', 'sans' => /* @t */ 'Sin serifa', 'serif' => /* @t */ 'Con serifa', 'mono' => /* @t */ 'Monoespaciada'];

    /**
     * clave => [etiqueta, categoría, pila CSS, caras [archivo, pesos, estilo]]
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: list<array{0: string, 1: string, 2: string}>}>
     */
    private const CATALOG = [
        'system'   => [/* @t */ 'Sistema', 'system', 'system-ui, -apple-system, Segoe UI, Roboto, Helvetica Neue, Arial, sans-serif', []],
        'arial'    => ['Arial / Helvetica', 'system', 'Arial, Helvetica, sans-serif', []],
        'verdana'  => ['Verdana', 'system', 'Verdana, Geneva, sans-serif', []],
        'georgia'  => ['Georgia', 'system', 'Georgia, Times New Roman, Times, serif', []],
        'courier'  => ['Courier New', 'system', 'Courier New, Courier, monospace', []],

        'inter'      => ['Inter', 'sans', 'Inter, system-ui, sans-serif', [
            ['inter-latin-wght-normal.woff2', '100 900', 'normal'], ['inter-latin-wght-italic.woff2', '100 900', 'italic']]],
        'roboto'     => ['Roboto', 'sans', 'Roboto, system-ui, sans-serif', [
            ['roboto-latin-wght-normal.woff2', '100 900', 'normal'], ['roboto-latin-wght-italic.woff2', '100 900', 'italic']]],
        'open_sans'  => ['Open Sans', 'sans', 'Open Sans, system-ui, sans-serif', [
            ['open-sans-latin-wght-normal.woff2', '300 800', 'normal'], ['open-sans-latin-wght-italic.woff2', '300 800', 'italic']]],
        'lato'       => ['Lato', 'sans', 'Lato, system-ui, sans-serif', [
            ['lato-latin-400-normal.woff2', '400', 'normal'], ['lato-latin-400-italic.woff2', '400', 'italic'],
            ['lato-latin-700-normal.woff2', '700', 'normal'], ['lato-latin-700-italic.woff2', '700', 'italic']]],
        'montserrat' => ['Montserrat', 'sans', 'Montserrat, system-ui, sans-serif', [
            ['montserrat-latin-wght-normal.woff2', '100 900', 'normal'], ['montserrat-latin-wght-italic.woff2', '100 900', 'italic']]],

        'merriweather' => ['Merriweather', 'serif', 'Merriweather, Georgia, serif', [
            ['merriweather-latin-wght-normal.woff2', '300 900', 'normal'], ['merriweather-latin-wght-italic.woff2', '300 900', 'italic']]],
        'lora'         => ['Lora', 'serif', 'Lora, Georgia, serif', [
            ['lora-latin-wght-normal.woff2', '400 700', 'normal'], ['lora-latin-wght-italic.woff2', '400 700', 'italic']]],
        'playfair'     => ['Playfair Display', 'serif', 'Playfair Display, Georgia, serif', [
            ['playfair-display-latin-wght-normal.woff2', '400 900', 'normal'], ['playfair-display-latin-wght-italic.woff2', '400 900', 'italic']]],

        'fira_code'      => ['Fira Code', 'mono', 'Fira Code, Courier New, monospace', [
            ['fira-code-latin-wght-normal.woff2', '300 700', 'normal']]],
        'jetbrains_mono' => ['JetBrains Mono', 'mono', 'JetBrains Mono, Courier New, monospace', [
            ['jetbrains-mono-latin-wght-normal.woff2', '100 800', 'normal'], ['jetbrains-mono-latin-wght-italic.woff2', '100 800', 'italic']]],
    ];

    public const DIR = '/assets/fonts/';

    public static function exists(mixed $key): bool
    {
        return is_string($key) && isset(self::CATALOG[$key]);
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::CATALOG);
    }

    public static function stack(string $key): string
    {
        return self::CATALOG[$key][2];
    }

    /** Nombre de la familia de los @font-face (primera de la pila). */
    public static function family(string $key): string
    {
        return explode(',', self::CATALOG[$key][2], 2)[0];
    }

    /** @return list<array{file: string, weight: string, style: string}> vacía para las fuentes del sistema */
    public static function faces(string $key): array
    {
        return array_map(static fn (array $f): array => ['file' => $f[0], 'weight' => $f[1], 'style' => $f[2]], self::CATALOG[$key][3]);
    }

    /**
     * Para el inspector del editor y el formulario de tipografía.
     *
     * @return array<string, array{label: string, category: string, stack: string, family: string, faces: list<array{file: string, weight: string, style: string}>}>
     */
    public static function schema(): array
    {
        $out = [];
        foreach (self::CATALOG as $key => [$label, $category, $stack]) {
            $out[$key] = ['label' => $key === 'system' ? t($label) : $label, 'category' => $category, 'stack' => $stack, 'family' => self::family($key), 'faces' => self::faces($key)];
        }
        return $out;
    }
}
