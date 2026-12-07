<?php
declare(strict_types=1);

namespace Kalyx\Domain\Audit;

use DateTimeImmutable;
use Kalyx\Core\Database\Connection;
use Kalyx\Domain\User\UserRepository;

defined('KALYX_ENTRY') || exit;

/**
 * Consultas de solo lectura sobre audit_logs para el visor del panel.
 * La escritura y la verificación de la cadena viven en Core\Security\AuditTrail.
 */
final class AuditLogRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @param array{action?: string, entity_type?: string, entity_id?: string, actor?: string,
     *              from?: ?DateTimeImmutable, to?: ?DateTimeImmutable} $filters
     *        from/to: límites [from, to) ya resueltos en la zona horaria del sitio.
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function search(array $filters, int $limit, int $offset): array
    {
        $where = [];
        $params = [];
        foreach (['action' => 'a.action', 'entity_type' => 'a.entity_type', 'entity_id' => 'a.entity_id'] as $key => $column) {
            if (($filters[$key] ?? '') !== '') {
                $where[] = "{$column} = ?";
                $params[] = $filters[$key];
            }
        }
        $actor = trim((string) ($filters['actor'] ?? ''));
        if ($actor === '-') {
            $where[] = 'a.actor_id IS NULL';
        } elseif ($actor !== '') {
            $where[] = "LOWER(u.email) LIKE ? ESCAPE '!'";
            $params[] = '%' . UserRepository::escapeLike(mb_strtolower($actor)) . '%';
        }
        if (($filters['from'] ?? null) instanceof DateTimeImmutable) {
            $where[] = 'a.created_at >= ?';
            $params[] = $this->db->timestamp($filters['from']);
        }
        if (($filters['to'] ?? null) instanceof DateTimeImmutable) {
            $where[] = 'a.created_at < ?';
            $params[] = $this->db->timestamp($filters['to']);
        }
        $from = ' FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_id'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where));

        return [
            'total' => (int) $this->db->scalar('SELECT COUNT(*)' . $from, $params),
            'rows' => $this->db->select(
                'SELECT a.id, a.actor_id, a.action, a.entity_type, a.entity_id, a.diff_payload, a.ip_address,
                        a.user_agent, a.previous_hash, a.current_hash, a.created_at, u.email AS actor_email'
                . $from . ' ORDER BY a.id DESC LIMIT ? OFFSET ?',
                [...$params, $limit, $offset]
            ),
        ];
    }

    /** @return list<string> acciones registradas alguna vez (para el filtro) */
    public function actions(): array
    {
        return array_map(strval(...), array_column($this->db->select('SELECT DISTINCT action FROM audit_logs ORDER BY action'), 'action'));
    }

    /** @return list<string> */
    public function entityTypes(): array
    {
        return array_map(strval(...), array_column($this->db->select('SELECT DISTINCT entity_type FROM audit_logs ORDER BY entity_type'), 'entity_type'));
    }
}
