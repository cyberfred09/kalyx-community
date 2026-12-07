<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent;

defined('KALYX_ENTRY') || exit;

/**
 * Error de los asistentes de IA (v3, V3-c) con mensajes para quien lo ve y su código HTTP: 422
 * datos no válidos, 429 tope alcanzado, 503 asistente no disponible.
 */
final class AgentException extends \RuntimeException
{
    /**
     * @param list<string> $messages para quien lo ve (el visitante: sin detalles internos)
     * @param string|null $detail causa interna (para la transcripción del panel)
     */
    public function __construct(private readonly array $messages, private readonly int $status = 422, public readonly ?string $detail = null)
    {
        parent::__construct(implode(' ', $messages));
    }

    /** @return list<string> */
    public function messages(): array
    {
        return $this->messages;
    }

    public function status(): int
    {
        return $this->status;
    }
}
