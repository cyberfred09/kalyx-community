<?php
declare(strict_types=1);

namespace Kalyx\Domain\User;

defined('KALYX_ENTRY') || exit;

/**
 * Operación de gestión de usuarios rechazada por validación o por una regla de negocio.
 * Los mensajes son aptos para mostrarse al usuario del panel.
 */
final class UserManagementException extends \DomainException
{
    /** @param list<string> $errors */
    public function __construct(private readonly array $errors, private readonly bool $forbidden = false)
    {
        parent::__construct(implode(' ', $errors));
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** true si es una regla de autorización (403) y no un error de datos (422). */
    public function isForbidden(): bool
    {
        return $this->forbidden;
    }
}
