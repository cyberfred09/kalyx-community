<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Errores de validación de un AST con la ruta JSON del nodo afectado
 * (p. ej. "regions.center_body.spaces[2].style.width"). El editor la usa
 * para señalar el nodo.
 */
final class ValidationErrors
{
    /** Tope de errores registrados: evita respuestas enormes ante entradas hostiles. */
    private const MAX = 100;

    /** @var list<array{path: string, message: string}> */
    private array $errors = [];

    public function add(string $path, string $message): void
    {
        if (count($this->errors) < self::MAX) {
            $this->errors[] = ['path' => $path, 'message' => $message];
        }
    }

    public function count(): int
    {
        return count($this->errors);
    }

    public function isEmpty(): bool
    {
        return $this->errors === [];
    }

    /** @return list<array{path: string, message: string}> */
    public function all(): array
    {
        return $this->errors;
    }

    public static function join(string $path, string|int $key): string
    {
        if (is_int($key)) {
            return $path . '[' . $key . ']';
        }
        return $path === '' ? $key : $path . '.' . $key;
    }
}
