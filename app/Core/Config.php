<?php
declare(strict_types=1);

namespace Kalyx\Core;

defined('KALYX_ENTRY') || exit;

/**
 * Configuración basada en arrays PHP (cacheables por OPcache).
 * Cada archivo config/<nombre>.php devuelve un array accesible como "<nombre>.clave".
 */
final class Config
{
    /** @param array<string, mixed> $items */
    public function __construct(private array $items = [])
    {
    }

    public static function load(string $directory): self
    {
        $items = [];
        foreach (glob(rtrim($directory, '/') . '/*.php') ?: [] as $file) {
            $name = basename($file, '.php');
            if (str_ends_with($name, '.example')) {
                continue;
            }
            $data = require $file;
            if (is_array($data)) {
                $items[$name] = $data;
            }
        }
        return new self($items);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->items;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    public function has(string $key): bool
    {
        $missing = new \stdClass();
        return $this->get($key, $missing) !== $missing;
    }

    public function set(string $key, mixed $value): void
    {
        $ref = &$this->items;
        foreach (explode('.', $key) as $segment) {
            if (!isset($ref[$segment]) || !is_array($ref[$segment])) {
                $ref[$segment] = [];
            }
            $ref = &$ref[$segment];
        }
        $ref = $value;
    }
}
