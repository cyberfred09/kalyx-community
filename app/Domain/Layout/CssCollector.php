<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Acumula reglas CSS por punto de corte y las serializa en orden (base → md → sm),
 * así que una anulación responsive siempre gana a la base con la misma especificidad.
 *
 * Última línea de defensa: aunque Style solo produce valores seguros, cada selector,
 * propiedad y valor se comprueba aquí contra una gramática mínima. Lo que no encaja
 * se descarta.
 */
final class CssCollector
{
    private const SELECTOR = '/^[.a-z0-9_\- >]+$/';
    private const PROPERTY = '/^-{0,2}[a-z][a-z\-]*$/';
    private const VALUE = '/^[#a-zA-Z0-9.%(), \/\-]+$/';

    private const FONT_FAMILY = '/^[A-Za-z][A-Za-z0-9 ]{0,60}$/';
    private const FONT_SRC = '~^(?:/[A-Za-z0-9._\-]+)*/assets/fonts/[a-z0-9\-]+\.woff2$~';
    private const FONT_WEIGHT = '/^[1-9]00(?: [1-9]00)?$/';

    /** @var array<string, array<string, array<string, string>>> punto de corte => selector => declaraciones */
    private array $rules = ['base' => [], 'md' => [], 'sm' => []];

    /** @var array<string, string> reglas @font-face, sin duplicados */
    private array $fontFaces = [];

    /**
     * Declara una fuente alojada (Fonts). Solo admite archivos .woff2 de assets/fonts/
     * del mismo origen y valores de una gramática mínima; lo demás se descarta.
     */
    public function fontFace(string $family, string $src, string $weight, string $style): void
    {
        if (!preg_match(self::FONT_FAMILY, $family) || !preg_match(self::FONT_SRC, $src)
            || !preg_match(self::FONT_WEIGHT, $weight) || !in_array($style, ['normal', 'italic'], true)) {
            return;
        }
        $this->fontFaces[$src] = "@font-face{font-family:{$family};src:url({$src}) format(\"woff2\");"
            . "font-weight:{$weight};font-style:{$style};font-display:swap}";
    }

    /** @param array<string, string> $declarations */
    public function add(string $breakpoint, string $selector, array $declarations): void
    {
        if ($declarations === [] || !isset($this->rules[$breakpoint]) || !preg_match(self::SELECTOR, $selector)) {
            return;
        }
        foreach ($declarations as $property => $value) {
            if (preg_match(self::PROPERTY, $property) && preg_match(self::VALUE, $value)) {
                $this->rules[$breakpoint][$selector][$property] = $value;
            }
        }
    }

    public function toCss(): string
    {
        $css = implode('', $this->fontFaces) . $this->block($this->rules['base']);
        foreach (LayoutValidator::BREAKPOINTS as $bp => $width) {
            if ($this->rules[$bp] !== []) {
                $css .= "@media (max-width:{$width}px){" . $this->block($this->rules[$bp]) . '}';
            }
        }
        return $css;
    }

    /** @param array<string, array<string, string>> $rules */
    private function block(array $rules): string
    {
        $css = '';
        foreach ($rules as $selector => $declarations) {
            $body = '';
            foreach ($declarations as $property => $value) {
                $body .= "{$property}:{$value};";
            }
            $css .= "{$selector}{{$body}}";
        }
        return $css;
    }
}
