<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent;

defined('KALYX_ENTRY') || exit;

/** Sin el módulo «Tickets»: el asistente no ofrece abrir tickets (V3-e2). */
final class NullTicketDesk implements TicketDesk
{
    public function available(): bool
    {
        return false;
    }

    public function categoryLabels(): array
    {
        return [];
    }

    public function open(int $userId, array $in, string $transcript, string $locale, int $conversationId, string $ip, string $ua): array
    {
        throw new AgentException([t('Ahora mismo no se pueden abrir tickets.')], 503);
    }

    public function listPath(string $locale): string
    {
        return '/';
    }
}
