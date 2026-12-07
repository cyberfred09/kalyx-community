<?php
declare(strict_types=1);

namespace Kalyx\Core\Security;

use DateTimeImmutable;
use DateTimeZone;
use Kalyx\Core\Database\Connection;

defined('KALYX_ENTRY') || exit;

/**
 * Registro de auditoría con hash encadenado (SHA-256).
 *
 * current_hash = sha256(JSON canónico de [previous_hash, actor, acción, entidad, id,
 *                                          diff, ip, user_agent, created_at])
 *
 * Alterar o borrar cualquier fila rompe la cadena a partir de ese punto;
 * verify() localiza la primera fila inconsistente. La tabla además es
 * append-only por trigger en la base de datos.
 */
final class AuditTrail
{
    private const TIME_FORMAT = 'Y-m-d\TH:i:s.uP';

    public function __construct(private readonly Connection $db)
    {
    }

    /** @param array<string, mixed>|null $diff */
    public function record(
        ?int $actorId,
        string $action,
        string $entityType,
        string $entityId,
        ?array $diff,
        string $ip,
        string $userAgent = '',
    ): void {
        $this->db->transaction(function (Connection $db) use ($actorId, $action, $entityType, $entityId, $diff, $ip, $userAgent): void {
            // Serializa las escrituras para que dos peticiones no encadenen sobre el mismo hash.
            $db->transactionLock('audit');
            $previous = $db->scalar('SELECT current_hash FROM audit_logs ORDER BY id DESC LIMIT 1');
            // El hash usa siempre la forma ISO en UTC; la columna recibe el formato del motor (ADR-0038).
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $createdAt = $now->format(self::TIME_FORMAT);
            $diffJson = $diff === null ? null : self::canonicalJson($diff);

            $db->insert('audit_logs', [
                'actor_id' => $actorId,
                'action' => $action,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'diff_payload' => $diffJson,
                'ip_address' => substr($ip, 0, 45),
                'user_agent' => $userAgent !== '' ? $userAgent : null,
                'previous_hash' => $previous,
                'current_hash' => self::hash(
                    is_string($previous) ? $previous : null,
                    $actorId, $action, $entityType, $entityId, $diffJson, $ip, $userAgent, $createdAt
                ),
                'created_at' => $db->timestamp($now),
            ]);
        });
    }

    /**
     * Recorre la cadena completa. Devuelve el id de la primera fila inválida o null si es íntegra.
     */
    public function verify(): ?int
    {
        $previous = null;
        foreach ($this->db->cursor('SELECT * FROM audit_logs ORDER BY id') as $row) {
            $diffJson = $row['diff_payload'] === null
                ? null
                : self::canonicalJson((array) json_decode((string) $row['diff_payload'], true, 512, JSON_THROW_ON_ERROR));
            $createdAt = (new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('UTC'))
                ->format(self::TIME_FORMAT);
            $expected = self::hash(
                $previous,
                $row['actor_id'] === null ? null : (int) $row['actor_id'],
                (string) $row['action'], (string) $row['entity_type'], (string) $row['entity_id'],
                $diffJson, (string) $row['ip_address'], (string) ($row['user_agent'] ?? ''), $createdAt
            );
            if ($row['previous_hash'] !== $previous || !hash_equals($expected, (string) $row['current_hash'])) {
                return (int) $row['id'];
            }
            $previous = (string) $row['current_hash'];
        }
        return null;
    }

    private static function hash(
        ?string $previous,
        ?int $actorId,
        string $action,
        string $entityType,
        string $entityId,
        ?string $diffJson,
        string $ip,
        string $userAgent,
        string $createdAt,
    ): string {
        return hash('sha256', json_encode(
            [$previous, $actorId, $action, $entityType, $entityId, $diffJson, substr($ip, 0, 45), $userAgent, $createdAt],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
    }

    /**
     * JSON con claves ordenadas recursivamente: JSONB reordena las claves al guardar,
     * así que el hash debe calcularse sobre una forma canónica.
     *
     * @param array<mixed> $data
     */
    private static function canonicalJson(array $data): string
    {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (!is_array($value)) {
                return $value;
            }
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            return array_map($sort, $value);
        };
        return json_encode($sort($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
