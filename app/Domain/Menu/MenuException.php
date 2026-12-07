<?php
declare(strict_types=1);

namespace Kalyx\Domain\Menu;

defined('KALYX_ENTRY') || exit;

/** Error de validación o de estado de un menú, con los mensajes por ruta del árbol. */
final class MenuException extends \DomainException
{
    /** @param array<string, string> $errors ruta (p. ej. "items.0.children.1.url") => mensaje */
    public function __construct(private readonly array $errors, private readonly int $status = 422)
    {
        parent::__construct((string) (reset($errors) ?: t('Menú no válido.')));
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function status(): int
    {
        return $this->status;
    }
}
