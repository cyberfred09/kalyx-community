<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

defined('KALYX_ENTRY') || exit;

/**
 * Herramienta que se ofrece al modelo (v3, V3-a; ADR-0055): nombre, descripción y esquema JSON
 * de la entrada (un objeto). La ejecuta KALYX, nunca el modelo: validate() comprueba la entrada
 * que propone el modelo antes de usarla (en streaming no la valida el proveedor).
 */
final class ToolSpec
{
    /** @param array<string, mixed> $schema esquema JSON de tipo object */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $schema,
    ) {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $name)) {
            throw new \InvalidArgumentException('Nombre de herramienta no válido: ' . $name);
        }
        if (($schema['type'] ?? null) !== 'object') {
            throw new \InvalidArgumentException('El esquema de una herramienta debe ser un objeto.');
        }
    }

    /**
     * Comprobación básica de la entrada contra el esquema: obligatorios, tipos de primer nivel,
     * enum, longitud máxima de los textos y sin propiedades de más si el esquema lo prohíbe.
     *
     * @param array<string, mixed> $input
     * @return string|null el error, o null si vale
     */
    public function validate(array $input): ?string
    {
        $props = is_array($this->schema['properties'] ?? null) ? $this->schema['properties'] : [];
        foreach ((array) ($this->schema['required'] ?? []) as $req) {
            if (!array_key_exists((string) $req, $input)) {
                return 'missing: ' . $req;
            }
        }
        foreach ($input as $key => $value) {
            $def = $props[$key] ?? null;
            if (!is_array($def)) {
                if (($this->schema['additionalProperties'] ?? true) === false) {
                    return 'unexpected: ' . $key;
                }
                continue;
            }
            $types = (array) ($def['type'] ?? []);
            if ($types !== [] && !array_filter($types, static fn (string $t): bool => self::is($t, $value))) {
                return 'type: ' . $key;
            }
            if (isset($def['enum']) && is_array($def['enum']) && !in_array($value, $def['enum'], true)) {
                return 'enum: ' . $key;
            }
            if (is_string($value) && isset($def['maxLength']) && mb_strlen($value) > (int) $def['maxLength']) {
                return 'maxLength: ' . $key;
            }
        }
        return null;
    }

    private static function is(string $type, mixed $v): bool
    {
        return match ($type) {
            'string' => is_string($v),
            'integer' => is_int($v),
            'number' => is_int($v) || is_float($v),
            'boolean' => is_bool($v),
            'array' => is_array($v) && array_is_list($v),
            'object' => is_array($v) && ($v === [] || !array_is_list($v)),
            'null' => $v === null,
            default => false,
        };
    }
}
