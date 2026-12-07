<?php
declare(strict_types=1);

namespace Modules\Forms\Domain;

defined('KALYX_ENTRY') || exit;

/**
 * Operación sobre formularios rechazada, con el código HTTP sugerido. Los errores pueden
 * llevar ruta (definición: "fields[3].label") o clave de campo (respuesta: "f_ab12cd34").
 */
final class FormException extends \DomainException
{
    /** @param array<int|string, string> $errors */
    public function __construct(private readonly array $errors, private readonly int $status = 422)
    {
        parent::__construct((string) (array_values($errors)[0] ?? t('Operación no válida.')));
    }

    /** @return array<int|string, string> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function status(): int
    {
        return $this->status;
    }
}
