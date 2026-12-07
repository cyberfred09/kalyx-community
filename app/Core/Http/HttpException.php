<?php
declare(strict_types=1);

namespace Kalyx\Core\Http;

defined('KALYX_ENTRY') || exit;

/**
 * Error HTTP controlado: su mensaje es seguro para mostrarse al usuario.
 */
final class HttpException extends \RuntimeException
{
    /** @param array<string, string> $headers */
    public function __construct(
        private readonly int $status,
        string $message = '',
        private readonly array $headers = [],
    ) {
        parent::__construct($message !== '' ? $message : self::defaultMessage($status), $status);
    }

    public function status(): int
    {
        return $this->status;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    private static function defaultMessage(int $status): string
    {
        return match ($status) {
            400 => t('Petición incorrecta'),
            401 => t('Autenticación requerida'),
            403 => t('Acceso denegado'),
            404 => t('Página no encontrada'),
            405 => t('Método no permitido'),
            429 => t('Demasiadas peticiones'),
            503 => t('Servicio no disponible'),
            default => t('Error'),
        };
    }
}
