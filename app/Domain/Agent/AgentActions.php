<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent;

use DateTimeImmutable;
use DateTimeZone;
use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Domain\Agenda\Agenda;
use Kalyx\Domain\Agenda\AgendaException;
use Kalyx\Domain\Site\SiteProfile;

defined('KALYX_ENTRY') || exit;

/**
 * Acciones del asistente (v3, V3-c2; R6): el modelo solo las **propone** (avisar al departamento
 * o reservar una llamada); se ejecutan cuando el visitante pulsa el botón de la tarjeta con el
 * resumen. La acción queda guardada en el servidor ligada a la conversación: solo quien tiene su
 * identificador (el navegador del visitante) puede confirmarla, y una sola vez.
 *
 * Topes (A4): por conversación, por IP y día y por día en todo el sitio. Caducan a los 30 min.
 *
 * V3-e2: en el nivel 2, la acción «ticket» abre un ticket a nombre del cliente de la sesión con la
 * transcripción (TicketDesk). La conversación tiene que ser de ese cliente.
 */
final class AgentActions
{
    public const TTL_MINUTES = 30;
    /** Propuestas por conversación, confirmadas o no (el modelo no puede llenar la pantalla de tarjetas). */
    public const MAX_PROPOSALS = 6;

    public function __construct(
        private readonly Connection $db,
        private readonly AgentLevels $levels,
        private readonly AgentConversations $conversations,
        private readonly AgentNotifier $notifier,
        private readonly ?Agenda $agenda,
        private readonly RateLimiter $limiter,
        private readonly SiteProfile $profile,
        private readonly TicketDesk $desk,
    ) {
    }

    public function canPropose(int $conversationId): bool
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM agent_actions WHERE conversation_id = ?', [$conversationId]) < self::MAX_PROPOSALS;
    }

    /**
     * @param 'notify'|'call'|'ticket' $kind
     * @param array<string, string> $payload
     * @return array<string, mixed> la tarjeta para el visitante (card())
     */
    public function propose(int $conversationId, string $kind, array $payload): array
    {
        $id = (int) $this->db->insert('agent_actions', ['conversation_id' => $conversationId, 'kind' => $kind,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => $this->db->timestamp()]);
        return self::card(['id' => $id, 'kind' => $kind, 'status' => 'proposed', 'payload' => $payload]);
    }

    /**
     * Tarjeta con el resumen que confirma el visitante: título, líneas, botón y aviso de datos.
     *
     * @param array{id: int|null, kind: string, status: string, payload: array<string, string>} $a
     * @return array{id: int|null, kind: string, status: string, title: string, lines: list<string>, button: string, note: string}
     */
    public static function card(array $a): array
    {
        $p = $a['payload'];
        $lines = [];
        if ($a['kind'] === 'call' && class_exists(Agenda::class)) {
            $lines[] = t('Cuándo: {fecha}', ['fecha' => tdate(Agenda::local((string) $p['start']), 'full')]);
        }
        $lines[] = t('Nombre: {nombre}', ['nombre' => $p['name'] ?? '']);
        foreach (['contact' => t('Contacto: {dato}', ['dato' => $p['contact'] ?? '']), 'phone' => t('Teléfono: {dato}', ['dato' => $p['phone'] ?? '']),
            'email' => t('Correo: {dato}', ['dato' => $p['email'] ?? ''])] as $k => $line) {
            if (($p[$k] ?? '') !== '') {
                $lines[] = $line;
            }
        }
        if (($p['message'] ?? '') !== '') {
            $lines[] = t('Mensaje: {texto}', ['texto' => $p['message']]);
        }
        if (($p['topic'] ?? '') !== '') {
            $lines[] = t('Motivo: {texto}', ['texto' => $p['topic']]);
        }
        if ($a['kind'] === 'ticket') {
            $lines = array_values(array_filter([t('Asunto: {texto}', ['texto' => $p['subject'] ?? '']),
                t('Categoría: {texto}', ['texto' => $p['category_label'] ?? ($p['category'] ?? '')]),
                ($p['order'] ?? '') !== '' ? t('Pedido: {ref}', ['ref' => $p['order']]) : '',
                t('Mensaje: {texto}', ['texto' => $p['message'] ?? ''])]));
            return ['id' => $a['id'], 'kind' => 'ticket', 'status' => $a['status'], 'title' => t('Abrir un ticket de soporte'), 'lines' => $lines,
                'button' => t('Abrir ticket'), 'note' => t('Al pulsar «Abrir ticket», el equipo de soporte recibirá este resumen y la conversación con el asistente.')];
        }
        $call = $a['kind'] === 'call';
        return ['id' => $a['id'], 'kind' => $a['kind'], 'status' => $a['status'],
            'title' => $call ? t('Reservar una llamada') : t('Enviar tu mensaje al departamento'),
            'lines' => $lines,
            'button' => $call ? t('Reservar') : t('Enviar'),
            'note' => $call ? t('Al pulsar «Reservar» guardamos estos datos para llamarte.') : t('Al pulsar «Enviar», el departamento recibirá estos datos para responderte.')];
    }

    /**
     * El visitante confirma o cancela una acción propuesta.
     *
     * @param callable(string): string $url ruta del panel → URL (para el aviso al departamento)
     * @param int|null $userId cliente de la sesión (nivel 2): la conversación tiene que ser suya
     * @return array{ok: bool, status: string, message: string, http: int, link?: string} link: ruta del ticket abierto
     */
    public function decide(string $token, int $level, int $actionId, bool $confirm, string $ip, callable $url, ?DateTimeImmutable $now = null, ?int $userId = null, string $ua = ''): array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $conv = $this->conversations->find($token, $level, $userId);
        $row = $conv === null ? null : $this->db->selectOne('SELECT id, conversation_id, kind, status, payload, created_at FROM agent_actions WHERE id = ? AND conversation_id = ?',
            [$actionId, (int) $conv['id']]);
        if ($row === null) {
            return ['ok' => false, 'status' => 'missing', 'message' => t('Esta acción ya no existe.'), 'http' => 404];
        }
        $convId = (int) $conv['id'];
        if ($row['status'] !== 'proposed') {
            return ['ok' => $row['status'] === 'done', 'status' => (string) $row['status'], 'message' => self::statusMessage((string) $row['status'], (string) $row['kind']), 'http' => 409];
        }
        $expired = (new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')))->modify('+' . self::TTL_MINUTES . ' minutes') < $now;
        if ($expired || !$confirm) {
            $status = $expired ? 'expired' : 'cancelled';
            $this->finish($actionId, $status, null, null, $now);
            return ['ok' => false, 'status' => $status, 'message' => self::statusMessage($status, (string) $row['kind']), 'http' => $expired ? 410 : 200];
        }
        $config = $this->levels->get($level);
        $payload = json_decode((string) $row['payload'], true) ?: [];
        $kind = (string) $row['kind'];
        $enabled = match ($kind) {
            'call' => $this->agenda !== null && in_array('agenda', $config['tools'], true),
            'ticket' => in_array('ticket_open', $config['tools'], true) && $this->desk->available() && $userId !== null,
            default => AgentNotifier::channels($config) !== [],
        };
        if (!$enabled || !$this->levels->isAvailable($level)) {
            return ['ok' => false, 'status' => 'proposed', 'message' => t('Ahora mismo no se puede hacer. Usa el contacto del departamento, por favor.'), 'http' => 503];
        }
        $ipKey = 'agent:act:' . hash('sha256', $ip);
        $dayAgo = $this->db->timestamp($now->modify('-1 day'));
        if ((int) $this->db->scalar("SELECT COUNT(*) FROM agent_actions WHERE conversation_id = ? AND status = 'done'", [$convId]) >= $config['actions_per_conversation']
            || $this->limiter->tooManyAttempts($ipKey, $config['actions_per_ip_day'])
            || (int) $this->db->scalar("SELECT COUNT(*) FROM agent_actions WHERE status = 'done' AND decided_at > ?", [$dayAgo]) >= $config['actions_per_day']) {
            return ['ok' => false, 'status' => 'proposed', 'message' => t('Se ha alcanzado el máximo de avisos por ahora. Usa el contacto del departamento, por favor.'), 'http' => 429];
        }
        // Se reclama antes de actuar: un doble clic no envía dos veces.
        if ($this->db->execute("UPDATE agent_actions SET status = 'done', decided_at = ? WHERE id = ? AND status = 'proposed'", [$this->db->timestamp($now), $actionId]) === 0) {
            return ['ok' => false, 'status' => 'done', 'message' => self::statusMessage('done', $kind), 'http' => 409];
        }
        $this->limiter->hit($ipKey, 86400);
        if ($kind === 'ticket' && $userId !== null) {
            return $this->openTicket($actionId, $convId, $userId, $payload, (string) ($conv['locale'] ?? ''), $ip, $ua, $now);
        }
        $site = $this->profile->name();
        if ($kind === 'call' && $this->agenda !== null) {
            try {
                $start = new DateTimeImmutable((string) $payload['start'], new DateTimeZone('UTC'));
                $appointment = $this->agenda->book($start, ['name' => (string) ($payload['name'] ?? ''), 'email' => (string) ($payload['email'] ?? ''),
                    'phone' => (string) ($payload['phone'] ?? ''), 'topic' => (string) ($payload['topic'] ?? ''), 'locale' => (string) ($payload['locale'] ?? '')], $convId, 'agent', $now);
            } catch (AgendaException $e) {
                $this->finish($actionId, 'failed', 'slot taken', null, $now);
                return ['ok' => false, 'status' => 'failed', 'message' => $e->getMessage(), 'http' => 409];
            }
            $when = tdate(Agenda::local((string) $payload['start']), 'full');
            $lines = [t('Cuándo: {fecha}', ['fecha' => $when]), t('Nombre: {nombre}', ['nombre' => $payload['name'] ?? ''])];
            foreach (['phone' => 'Teléfono: {dato}', 'email' => 'Correo: {dato}'] as $k => $label) {
                if (($payload[$k] ?? '') !== '') {
                    $lines[] = t($label, ['dato' => $payload[$k]]);
                }
            }
            if (($payload['topic'] ?? '') !== '') {
                $lines[] = t('Motivo: {texto}', ['texto' => $payload['topic']]);
            }
            array_push($lines, '', t('Agenda: {url}', ['url' => $url('/admin/agenda')]), t('Conversación: {url}', ['url' => $url('/admin/assistants/conversations/' . $convId)]));
            $sent = $this->notifier->send($config, t('{sitio} · Nueva llamada reservada', ['sitio' => $site]), implode("\n", $lines));
            $this->finish($actionId, 'done', self::summary($sent), $appointment, $now);
            $msg = t('Llamada reservada para el {fecha}. ¡Gracias!', ['fecha' => $when]);
            $this->conversations->note($convId, '✓ ' . $msg);
            return ['ok' => true, 'status' => 'done', 'message' => $msg, 'http' => 200];
        }
        $sent = $this->notifier->send($config, t('{sitio} · Aviso del asistente', ['sitio' => $site]), implode("\n", [
            t('Nombre: {nombre}', ['nombre' => $payload['name'] ?? '']), t('Contacto: {dato}', ['dato' => $payload['contact'] ?? '']), '',
            t('Mensaje:'), (string) ($payload['message'] ?? ''), '',
            t('Conversación: {url}', ['url' => $url('/admin/assistants/conversations/' . $convId)]),
        ]));
        if (array_filter($sent, static fn (?string $v): bool => $v === null) === []) {
            $this->finish($actionId, 'failed', self::summary($sent), null, $now);
            return ['ok' => false, 'status' => 'failed', 'message' => t('No se ha podido enviar ahora mismo. Usa el contacto del departamento, por favor.'), 'http' => 502];
        }
        $this->finish($actionId, 'done', self::summary($sent), null, $now);
        $msg = t('Mensaje enviado al departamento. Te responderán lo antes posible.');
        $this->conversations->note($convId, '✓ ' . $msg);
        return ['ok' => true, 'status' => 'done', 'message' => $msg, 'http' => 200];
    }

    /**
     * Abre el ticket confirmado con la transcripción de la conversación (V3-e2).
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status: string, message: string, http: int, link?: string}
     */
    private function openTicket(int $actionId, int $convId, int $userId, array $payload, string $locale, string $ip, string $ua, DateTimeImmutable $now): array
    {
        $in = ['subject' => (string) ($payload['subject'] ?? ''), 'category' => (string) ($payload['category'] ?? ''), 'order' => (string) ($payload['order'] ?? ''),
            'body' => (string) ($payload['message'] ?? '')];
        try {
            $ticket = $this->desk->open($userId, $in, $this->conversations->transcript($convId), $locale, $convId, $ip, $ua);
        } catch (AgentException $e) {
            $this->finish($actionId, 'failed', mb_substr($e->getMessage(), 0, 300), null, $now);
            return ['ok' => false, 'status' => 'failed', 'message' => $e->getMessage(), 'http' => $e->status()];
        }
        $this->finish($actionId, 'done', 'ticket #' . $ticket['id'], null, $now, $ticket['id']);
        $msg = t('Ticket #{n} abierto. El equipo de soporte te responderá en «Mis tickets» y te avisaremos por correo.', ['n' => $ticket['id']]);
        $this->conversations->note($convId, '✓ ' . $msg);
        return ['ok' => true, 'status' => 'done', 'message' => $msg, 'http' => 200, 'link' => $ticket['path']];
    }

    /**
     * Acciones de una conversación, para el panel.
     *
     * @return list<array<string, mixed>>
     */
    public function forConversation(int $conversationId): array
    {
        return array_map(static function (array $r): array {
            $r['payload'] = json_decode((string) $r['payload'], true) ?: [];
            return $r;
        }, $this->db->select('SELECT id, kind, status, payload, result, appointment_id, ticket_id, created_at, decided_at FROM agent_actions WHERE conversation_id = ? ORDER BY id', [$conversationId]));
    }

    public static function statusMessage(string $status, string $kind): string
    {
        return match ($status) {
            'done' => match ($kind) {
                'call' => t('Esta llamada ya está reservada.'),
                'ticket' => t('Este ticket ya está abierto.'),
                default => t('Este mensaje ya se ha enviado.'),
            },
            'cancelled' => t('Cancelado. No se ha enviado nada.'),
            'expired' => t('Ha pasado demasiado tiempo. Pídeselo de nuevo al asistente, por favor.'),
            default => t('No se ha podido hacer. Usa el contacto del departamento, por favor.'),
        };
    }

    private function finish(int $id, string $status, ?string $result, ?int $appointment, DateTimeImmutable $now, ?int $ticket = null): void
    {
        $this->db->execute('UPDATE agent_actions SET status = ?, result = ?, appointment_id = ?, ticket_id = ?, decided_at = ? WHERE id = ?',
            [$status, $result !== null ? mb_substr($result, 0, 300) : null, $appointment, $ticket, $this->db->timestamp($now), $id]);
    }

    /** @param array<string, string|null> $sent */
    private static function summary(array $sent): string
    {
        if ($sent === []) {
            return 'no channels';
        }
        $out = [];
        foreach ($sent as $channel => $error) {
            $out[] = $channel . ': ' . ($error ?? 'ok');
        }
        return implode('; ', $out);
    }
}
