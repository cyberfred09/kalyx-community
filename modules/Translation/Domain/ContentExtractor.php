<?php
declare(strict_types=1);

namespace Modules\Translation\Domain;

use Kalyx\Domain\Layout\Widget\TranslatableWidget;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;

defined('KALYX_ENTRY') || exit;

/**
 * Saca de una estructura de página solo los textos que cada widget declara traducibles
 * (TranslatableWidget, A3) y vuelve a ponerlos traducidos. Estructura, estilos, enlaces y medios
 * no se tocan: lo que no se declara no sale nunca hacia un proveedor.
 */
final class ContentExtractor
{
    public function __construct(private readonly WidgetRegistry $widgets)
    {
    }

    /**
     * @param array<string, mixed> $structure
     * @return array<string, array{text: string, html: bool}> clave estable => texto
     */
    public function extract(array $structure): array
    {
        $out = [];
        $this->walk($structure, function (array $node) use (&$out): void {
            foreach ($this->spec((string) $node['widget']) as $path => $format) {
                foreach (self::resolve($node['props'], explode('.', $path)) as $concrete => $value) {
                    if (is_string($value) && self::worthTranslating($value)) {
                        $out[$node['id'] . '|' . $concrete] = ['text' => $value, 'html' => $format === 'html'];
                    }
                }
            }
        });
        return $out;
    }

    /**
     * @param array<string, mixed> $structure
     * @param array<string, string> $translated clave => texto traducido (las claves desconocidas se ignoran)
     * @return array<string, mixed>
     */
    public function apply(array $structure, array $translated): array
    {
        return $this->map($structure, function (array $node) use ($translated): array {
            // Solo las rutas que el widget declara traducibles: una respuesta no puede cambiar
            // un enlace, un medio ni un estilo aunque traiga su clave.
            foreach ($this->spec((string) $node['widget']) as $pattern => $format) {
                foreach (array_keys(self::resolve($node['props'], explode('.', $pattern))) as $concrete) {
                    $key = $node['id'] . '|' . $concrete;
                    if (isset($translated[$key])) {
                        $node['props'] = self::set($node['props'], explode('.', (string) $concrete), $translated[$key]);
                    }
                }
            }
            return $node;
        });
    }

    /** ¿Tiene letras? Números, símbolos y vacíos no se envían. */
    private static function worthTranslating(string $s): bool
    {
        return preg_match('/\p{L}{2,}/u', strip_tags($s)) === 1;
    }

    /** @return array<string, 'text'|'html'> */
    private function spec(string $widget): array
    {
        $w = $this->widgets->get($widget);
        return $w instanceof TranslatableWidget ? $w->translatable() : [];
    }

    /** @param callable(array<string, mixed>): void $fn */
    private function walk(mixed $node, callable $fn): void
    {
        if (!is_array($node)) {
            return;
        }
        if (self::isWidget($node)) {
            $fn($node);
            return;
        }
        foreach ($node as $child) {
            $this->walk($child, $fn);
        }
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $fn */
    private function map(mixed $node, callable $fn): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        if (self::isWidget($node)) {
            return $fn($node);
        }
        foreach ($node as $k => $child) {
            $node[$k] = $this->map($child, $fn);
        }
        return $node;
    }

    /** @param array<mixed> $node */
    private static function isWidget(array $node): bool
    {
        return ($node['type'] ?? null) === 'widget' && is_string($node['widget'] ?? null) && is_string($node['id'] ?? null) && is_array($node['props'] ?? null);
    }

    /**
     * Valores de una ruta con comodines: ['slides', '*', 'heading'] → ['slides.0.heading' => …].
     *
     * @param list<string> $segments
     * @return array<string, mixed>
     */
    private static function resolve(mixed $value, array $segments, string $prefix = ''): array
    {
        if ($segments === []) {
            return [$prefix => $value];
        }
        if (!is_array($value)) {
            return [];
        }
        $head = array_shift($segments);
        $keys = $head === '*' ? array_keys($value) : (array_key_exists($head, $value) ? [$head] : []);
        $out = [];
        foreach ($keys as $k) {
            $out += self::resolve($value[$k], $segments, $prefix === '' ? (string) $k : $prefix . '.' . $k);
        }
        return $out;
    }

    /** @param list<string> $segments */
    private static function set(mixed $value, array $segments, string $text): mixed
    {
        if ($segments === []) {
            return is_string($value) ? $text : $value; // solo se sustituye texto por texto
        }
        $head = array_shift($segments);
        if (!is_array($value) || $head === '*') {
            return $value;
        }
        $key = array_is_list($value) && ctype_digit($head) ? (int) $head : $head;
        if (!array_key_exists($key, $value)) {
            return $value;
        }
        $value[$key] = self::set($value[$key], $segments, $text);
        return $value;
    }
}
