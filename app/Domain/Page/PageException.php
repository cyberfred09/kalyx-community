<?php
declare(strict_types=1);

namespace Kalyx\Domain\Page;

defined('KALYX_ENTRY') || exit;

/**
 * Operación sobre páginas o partes rechazada. Lleva el código HTTP sugerido:
 * 403 (regla de permisos), 404, 409 (conflicto de revisión) o 422 (datos).
 */
final class PageException extends \DomainException
{
    /**
     * @param list<string|array{path: string, message: string}> $errors
     * @param int|string|null $current revisión (o hash de parte) actual en un 409
     */
    public function __construct(
        private readonly array $errors,
        private readonly int $status = 422,
        private readonly int|string|null $current = null,
    ) {
        $first = $errors[0] ?? t('Operación no válida.');
        parent::__construct(is_array($first) ? $first['message'] : $first);
    }

    /** @return list<string|array{path: string, message: string}> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** @return list<string> solo los mensajes (para mostrarlos en un formulario) */
    public function messages(): array
    {
        return array_map(static fn (string|array $e): string => is_array($e) ? ($e['path'] !== '' ? "{$e['path']}: " : '') . $e['message'] : $e, $this->errors);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function current(): int|string|null
    {
        return $this->current;
    }

    public static function notFound(): self
    {
        return new self([t('La página no existe.')], 404);
    }
}
