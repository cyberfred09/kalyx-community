<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Estructura de maquetación rechazada. Lleva la lista de errores con su ruta JSON.
 */
final class LayoutException extends \DomainException
{
    /** @param list<array{path: string, message: string}> $errors */
    public function __construct(private readonly array $errors, private readonly int $status = 422)
    {
        parent::__construct($errors[0]['message'] ?? t('Estructura no válida.'));
    }

    /** @return list<array{path: string, message: string}> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** Código HTTP sugerido: 422 (contenido inválido) o 413 (demasiado grande). */
    public function status(): int
    {
        return $this->status;
    }
}
