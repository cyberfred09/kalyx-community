<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Conversaciones de los asistentes (v3, V3-c; R9, R15). Sin cookies: el navegador guarda un
 * identificador aleatorio (en sessionStorage) y aquí solo su huella SHA-256. De la persona solo
 * se guarda la IP abreviada. Se borran solas pasados los días de retención (30 por defecto).
 *
 * Nivel 2 (V3-e2): la conversación es del cliente de la sesión (user_id) y solo él la puede seguir;
 * se borra con su cuenta.
 */
final class AgentConversations
{
    public const RETENTION = 'agent.retention_days';
    public const DEFAULT_RETENTION = 30;
    /** Mensajes anteriores que se envían al modelo como contexto. */
    public const HISTORY = 12;
    public const PER_PAGE = 30;

    public function __construct(
        private readonly Connection $db,
        private readonly SiteSettings $settings,
        private readonly AuditTrail $audit,
    ) {
    }

    /** IP abreviada: /24 en IPv4 («203.0.113.0») y /48 en IPv6. */
    public static function ipPrefix(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return '';
        }
        $keep = strlen($bin) === 4 ? 3 : 6;
        return (string) inet_ntop(substr($bin, 0, $keep) . str_repeat("\0", strlen($bin) - $keep));
    }

    public static function validToken(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[a-f0-9]{48}$/', $token) === 1;
    }

    /** @return array{token: string, id: int} */
    public function start(int $level, string $locale, string $ip, string $pagePath, ?int $userId = null): array
    {
        $token = bin2hex(random_bytes(24));
        $now = $this->db->timestamp();
        $id = (int) $this->db->insert('agent_conversations', ['token_hash' => hash('sha256', $token), 'level' => $level, 'locale' => mb_substr($locale, 0, 10),
            'ip_prefix' => self::ipPrefix($ip), 'page_path' => mb_substr($pagePath, 0, 500), 'user_id' => $userId, 'created_at' => $now, 'last_at' => $now]);
        return ['token' => $token, 'id' => $id];
    }

    /**
     * @param int|null $userId cliente de la sesión: obligatorio desde el nivel 2 (la conversación
     *     tiene que ser suya); en el nivel 1, null
     * @return array<string, mixed>|null
     */
    public function find(string $token, int $level, ?int $userId = null): ?array
    {
        if (!self::validToken($token) || ($level >= 2 && $userId === null)) {
            return null;
        }
        $owner = $userId === null ? 'user_id IS NULL' : 'user_id = ?';
        return $this->db->selectOne('SELECT id, level, locale, turns, rating FROM agent_conversations WHERE token_hash = ? AND level = ? AND ' . $owner,
            array_merge([hash('sha256', $token), $level], $userId === null ? [] : [$userId]));
    }

    /** @return list<array{role: string, content: string}> los últimos mensajes, en orden */
    public function history(int $id): array
    {
        $rows = $this->db->select('SELECT role, content FROM agent_messages WHERE conversation_id = ? AND error IS NULL ORDER BY id DESC LIMIT ' . self::HISTORY, [$id]);
        return array_reverse(array_map(static fn (array $r): array => ['role' => (string) $r['role'], 'content' => (string) $r['content']], $rows));
    }

    /**
     * Transcripción para un ticket abierto desde el asistente (V3-e2): los últimos mensajes con
     * respuesta, en orden y como texto.
     */
    public function transcript(int $id, int $max = 40): string
    {
        $rows = array_reverse($this->db->select('SELECT role, content FROM agent_messages WHERE conversation_id = ? AND error IS NULL ORDER BY id DESC LIMIT ' . max(1, $max), [$id]));
        $lines = [t('Conversación con el asistente:')];
        foreach ($rows as $r) {
            $lines[] = ($r['role'] === 'user' ? t('Cliente') : t('Asistente')) . ': ' . trim((string) $r['content']);
        }
        return implode("\n\n", $lines);
    }

    /**
     * Guarda la pregunta y la respuesta (o el error, que no se envía al modelo en los turnos
     * siguientes) y suma el turno.
     *
     * @param array{text: string, sources: list<array{title: string, url: string}>, tools: list<array{name: string, ok: bool}>, input_tokens: int, output_tokens: int, model: string}|null $result
     */
    public function record(int $id, string $question, ?array $result, ?string $error = null): void
    {
        $this->db->transaction(function () use ($id, $question, $result, $error): void {
            $now = $this->db->timestamp();
            $this->db->insert('agent_messages', ['conversation_id' => $id, 'role' => 'user', 'content' => $question, 'error' => $error !== null ? 'unanswered' : null, 'created_at' => $now]);
            $this->db->insert('agent_messages', ['conversation_id' => $id, 'role' => 'assistant', 'content' => $result['text'] ?? '',
                'sources' => json_encode($result['sources'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'tools' => json_encode($result['tools'] ?? [], JSON_UNESCAPED_UNICODE), 'input_tokens' => $result['input_tokens'] ?? 0,
                'output_tokens' => $result['output_tokens'] ?? 0, 'model' => $result['model'] ?? '', 'error' => $error !== null ? mb_substr($error, 0, 300) : null, 'created_at' => $now]);
            $this->db->execute('UPDATE agent_conversations SET turns = turns + 1, input_tokens = input_tokens + ?, output_tokens = output_tokens + ?, last_at = ? WHERE id = ?',
                [$result['input_tokens'] ?? 0, $result['output_tokens'] ?? 0, $now, $id]);
        });
    }

    /** Nota del asistente sin turno del modelo (p. ej. «✓ Mensaje enviado»): queda en el historial. */
    public function note(int $id, string $text): void
    {
        $now = $this->db->timestamp();
        $this->db->insert('agent_messages', ['conversation_id' => $id, 'role' => 'assistant', 'content' => mb_substr($text, 0, 2000), 'created_at' => $now]);
        $this->db->execute('UPDATE agent_conversations SET last_at = ? WHERE id = ?', [$now, $id]);
    }

    /** Valoración del visitante (1 útil, -1 no útil). */
    public function rate(string $token, int $level, int $rating, ?int $userId = null): bool
    {
        $c = $this->find($token, $level, $userId);
        if ($c === null || !in_array($rating, [-1, 1], true)) {
            return false;
        }
        $this->db->execute('UPDATE agent_conversations SET rating = ? WHERE id = ?', [$rating, (int) $c['id']]);
        return true;
    }

    // ------------------------------------------------------------------ panel

    /**
     * @param array{level?: int|null, rating?: string, page?: int} $filters rating: '', 'up', 'down', 'none'
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function list(array $filters): array
    {
        $where = [];
        $params = [];
        if (isset($filters['level']) && $filters['level'] !== null) {
            $where[] = 'level = ?';
            $params[] = (int) $filters['level'];
        }
        $where[] = match ($filters['rating'] ?? '') {
            'up' => 'rating = 1',
            'down' => 'rating = -1',
            'none' => 'rating IS NULL',
            default => '1 = 1',
        };
        $sql = ' FROM agent_conversations WHERE ' . implode(' AND ', $where);
        $total = (int) $this->db->scalar('SELECT COUNT(*)' . $sql, $params);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min($pages, (int) ($filters['page'] ?? 1)));
        $rows = $this->db->select('SELECT id, level, locale, ip_prefix, page_path, turns, input_tokens, output_tokens, rating, created_at, last_at, user_id,
            (SELECT email FROM users WHERE users.id = agent_conversations.user_id) AS customer_email,
            (SELECT content FROM agent_messages m WHERE m.conversation_id = agent_conversations.id AND m.role = \'user\' ORDER BY m.id LIMIT 1) AS first_question'
            . $sql . ' ORDER BY last_at DESC, id DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $params);
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @return array{conversation: array<string, mixed>, messages: list<array<string, mixed>>}|null */
    public function view(int $id): ?array
    {
        $c = $this->db->selectOne('SELECT id, level, locale, ip_prefix, page_path, turns, input_tokens, output_tokens, rating, created_at, last_at, user_id,
            (SELECT email FROM users WHERE users.id = agent_conversations.user_id) AS customer_email FROM agent_conversations WHERE id = ?', [$id]);
        if ($c === null) {
            return null;
        }
        $messages = array_map(static function (array $m): array {
            $m['sources'] = json_decode((string) $m['sources'], true) ?: [];
            $m['tools'] = json_decode((string) $m['tools'], true) ?: [];
            return $m;
        }, $this->db->select('SELECT id, role, content, sources, tools, input_tokens, output_tokens, model, error, created_at FROM agent_messages WHERE conversation_id = ? ORDER BY id', [$id]));
        return ['conversation' => $c, 'messages' => $messages];
    }

    /** @param array<string, mixed> $actor */
    public function delete(array $actor, int $id, string $ip, string $ua): bool
    {
        return $this->db->transaction(function () use ($actor, $id, $ip, $ua): bool {
            if ($this->db->execute('DELETE FROM agent_conversations WHERE id = ?', [$id]) === 0) {
                return false;
            }
            $this->audit->record(isset($actor['id']) ? (int) $actor['id'] : null, 'agent.conversation_deleted', 'agent_conversation', (string) $id, [], $ip, $ua);
            return true;
        });
    }

    public function retentionDays(): int
    {
        $v = $this->settings->get(self::RETENTION);
        return is_int($v) && $v >= 1 && $v <= 365 ? $v : self::DEFAULT_RETENTION;
    }

    /**
     * @param array<string, mixed> $actor
     * @throws AgentException
     */
    public function setRetention(array $actor, mixed $days, string $ip, string $ua): void
    {
        $v = trim((string) (is_scalar($days) ? $days : ''));
        if (!ctype_digit($v) || (int) $v < 1 || (int) $v > 365) {
            throw new AgentException([t('La retención debe estar entre 1 y 365 días.')]);
        }
        $actorId = isset($actor['id']) ? (int) $actor['id'] : null;
        $old = $this->retentionDays();
        $this->db->transaction(function () use ($v, $old, $actorId, $ip, $ua): void {
            $this->settings->set(self::RETENTION, (int) $v, $actorId);
            if ($old !== (int) $v) {
                $this->audit->record($actorId, 'agent.retention_changed', 'site_settings', self::RETENTION, ['days' => [$old, (int) $v]], $ip, $ua);
            }
        });
    }

    /** Borra las conversaciones sin actividad desde hace más de la retención. @return int borradas */
    public function purge(?\DateTimeImmutable $now = null): int
    {
        $cut = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-' . $this->retentionDays() . ' days');
        return $this->db->execute('DELETE FROM agent_conversations WHERE last_at < ?', [$this->db->timestamp($cut)]);
    }
}
