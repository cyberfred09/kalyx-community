<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

use Kalyx\Domain\Layout\Widget\WidgetRegistry;

defined('KALYX_ENTRY') || exit;

/**
 * Ids de medios referenciados en un AST (página o parte): las props de tipo "media" de
 * cada widget según su esquema. Sirve al renderizador (una consulta por documento) y al
 * índice de usos.
 */
final class MediaRefs
{
    /**
     * @param array<mixed> $structure AST normalizado (página o parte)
     * @return list<int>
     */
    public static function collect(array $structure, WidgetRegistry $widgets): array
    {
        $ids = [];
        $visit = static function (mixed $nodes) use (&$visit, &$ids, $widgets): void {
            if (!is_array($nodes)) {
                return;
            }
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                if (($node['type'] ?? null) === 'space') {
                    $visit($node['children'] ?? []);
                    continue;
                }
                $widget = is_string($node['widget'] ?? null) ? $widgets->get($node['widget']) : null;
                if ($widget === null) {
                    continue;
                }
                self::fromProps($widget->schema(), is_array($node['props'] ?? null) ? $node['props'] : [], $ids);
            }
        };
        $visit($structure['spaces'] ?? []);
        foreach (['header', 'center_body', 'footer'] as $region) {
            $visit($structure['regions'][$region]['spaces'] ?? []);
        }
        foreach ($structure['regions']['sidebars'] ?? [] as $sidebar) {
            $visit(is_array($sidebar) ? ($sidebar['spaces'] ?? []) : []);
        }
        return array_map('intval', array_keys($ids));
    }

    /**
     * Quita las referencias a medios de un AST (v4, V4-f: paquetes para otro sitio, donde esos ids
     * no existen o son otros archivos). Los elementos de lista que necesitan su medio se quitan.
     *
     * @param array<mixed> $structure
     * @return array{0: array<mixed>, 1: int} [estructura, medios quitados]
     */
    public static function strip(array $structure, WidgetRegistry $widgets): array
    {
        $count = 0;
        $visit = static function (array $nodes) use (&$visit, &$count, $widgets): array {
            foreach ($nodes as $i => $node) {
                if (!is_array($node)) {
                    continue;
                }
                if (($node['type'] ?? null) === 'space') {
                    $nodes[$i]['children'] = $visit(is_array($node['children'] ?? null) ? $node['children'] : []);
                    continue;
                }
                $widget = is_string($node['widget'] ?? null) ? $widgets->get($node['widget']) : null;
                if ($widget !== null && is_array($node['props'] ?? null)) {
                    $nodes[$i]['props'] = self::stripProps($widget->schema(), $node['props'], $count);
                }
            }
            return $nodes;
        };
        if (is_array($structure['spaces'] ?? null)) {
            $structure['spaces'] = $visit($structure['spaces']);
        }
        foreach (['header', 'center_body', 'footer'] as $region) {
            if (is_array($structure['regions'][$region]['spaces'] ?? null)) {
                $structure['regions'][$region]['spaces'] = $visit($structure['regions'][$region]['spaces']);
            }
        }
        foreach (is_array($structure['regions']['sidebars'] ?? null) ? $structure['regions']['sidebars'] : [] as $i => $sidebar) {
            if (is_array($sidebar['spaces'] ?? null)) {
                $structure['regions']['sidebars'][$i]['spaces'] = $visit($sidebar['spaces']);
            }
        }
        return [$structure, $count];
    }

    /**
     * @param array<string, array<string, mixed>> $schema
     * @param array<string, mixed> $props
     * @return array<string, mixed>
     */
    private static function stripProps(array $schema, array $props, int &$count): array
    {
        foreach ($schema as $prop => $def) {
            if (!array_key_exists($prop, $props)) {
                continue;
            }
            if ($def['type'] === 'media' && $props[$prop] !== null) {
                unset($props[$prop]);
                $count++;
            } elseif ($def['type'] === 'list' && is_array($props[$prop])) {
                $items = [];
                foreach ($props[$prop] as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $clean = self::stripProps($def['item'], $item, $count);
                    $lost = array_filter($def['item'], static fn (array $d, string $k): bool => $d['type'] === 'media' && ($d['required'] ?? false) && isset($item[$k]) && !isset($clean[$k]), ARRAY_FILTER_USE_BOTH);
                    if ($lost === []) {
                        $items[] = $clean;
                    }
                }
                $props[$prop] = $items;
            }
        }
        return $props;
    }

    /**
     * Medios de unas props según su esquema, incluidos los de listas (galerías, banners).
     *
     * @param array<string, array<string, mixed>> $schema
     * @param array<string, mixed> $props
     * @param array<int, true> $ids
     */
    public static function fromProps(array $schema, array $props, array &$ids): void
    {
        foreach ($schema as $prop => $def) {
            $value = $props[$prop] ?? null;
            if ($def['type'] === 'media' && is_int($value) && $value > 0) {
                $ids[$value] = true;
            } elseif ($def['type'] === 'list' && is_array($value)) {
                foreach ($value as $item) {
                    if (is_array($item)) {
                        self::fromProps($def['item'], $item, $ids);
                    }
                }
            }
        }
    }
}
