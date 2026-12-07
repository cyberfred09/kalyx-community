<?php
declare(strict_types=1);

namespace Kalyx\Domain\Media;

defined('KALYX_ENTRY') || exit;

/**
 * Operación sobre medios rechazada, con el código HTTP sugerido:
 * 404, 409 (en uso), 413 (demasiado grande), 415 (tipo no admitido) o 422 (datos).
 */
final class MediaException extends \DomainException
{
    /**
     * @param list<string> $errors
     * @param list<array{type: string, id: int, title: string, state: string, blocking: bool}> $usages dónde se usa (en un 409)
     */
    public function __construct(
        private readonly array $errors,
        private readonly int $status = 422,
        private readonly array $usages = [],
    ) {
        parent::__construct($errors[0] ?? t('Operación no válida.'));
    }

    /** @return list<string> */
    public function messages(): array
    {
        return $this->errors;
    }

    public function status(): int
    {
        return $this->status;
    }

    /** @return list<array{type: string, id: int, title: string, state: string, blocking: bool}> */
    public function usages(): array
    {
        return $this->usages;
    }
}
