<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Edition;
use Kalyx\Domain\Agenda\Agenda;
use Kalyx\Domain\Ai\AiService;
use Kalyx\Domain\Customer\CustomerAccounts;
use Kalyx\Domain\Knowledge\KnowledgeBase;

defined('KALYX_ENTRY') || exit;

/**
 * Configuración de los niveles de asistente (v3, V3-c; ADR-0055, A8): activo o no, colecciones de
 * la base de conocimiento, herramientas, instrucciones, bienvenida, contacto del departamento y
 * topes. En V3-c1 solo el nivel 1 (atención al visitante).
 *
 * Para activar el nivel 1 hace falta su uso de IA (agent_l1) con conexión y **tope diario** (es
 * público, A9) y al menos una colección pública.
 *
 * V3-c2: herramientas que actúan (avisar al departamento por correo o Telegram y pedir una
 * llamada en la agenda interna). El destino es siempre el de aquí y el visitante confirma cada
 * acción con un botón (R6); sus topes van con los demás límites.
 *
 * V3-e2: nivel 2, para clientes con sesión en «Mi cuenta → Asistente». Además de lo del nivel 1,
 * herramientas sobre los datos del propio cliente (customer_*) y abrir un ticket con su
 * confirmación. Necesita el área de cliente activa; el tope diario de agent_l2 también es
 * obligatorio. «Mensajes por hora» cuenta por cliente, no por IP.
 */
final class AgentLevels
{
    public const USES = [1 => 'agent_l1', 2 => 'agent_l2', 3 => 'agent_l3'];
    /** Herramientas por nivel; las tres primeras solo leen, las demás actúan con confirmación (V3-c2). */
    public const TOOLS = [
        1 => ['knowledge_search', 'product_datasheet', 'contact_info', 'notify_email', 'notify_telegram', 'agenda'],
        2 => ['knowledge_search', 'product_datasheet', 'contact_info', 'customer_orders', 'customer_downloads', 'customer_memberships', 'customer_account', 'ticket_open'],
    ];
    /** Las que se activan si el nivel aún no se ha guardado: solo las de lectura. */
    public const DEFAULT_TOOLS = [
        1 => ['knowledge_search', 'product_datasheet', 'contact_info'],
        2 => ['knowledge_search', 'product_datasheet', 'contact_info', 'customer_orders', 'customer_downloads', 'customer_memberships', 'customer_account'],
    ];
    public const LIMITS = [
        'max_turns' => [5, 100, 30],      // turnos por conversación: mínimo, máximo, por defecto
        'per_ip_hour' => [5, 500, 40],    // mensajes por IP y hora
        'message_max' => [200, 2000, 1000], // caracteres por mensaje
        'actions_per_conversation' => [1, 10, 2], // avisos o citas confirmados por conversación
        'actions_per_ip_day' => [1, 50, 5],       // por IP y día
        'actions_per_day' => [1, 500, 30],        // en todo el sitio, por día
    ];
    public const LIMIT_LABELS = [
        'max_turns' => /* @t */ 'Mensajes por conversación',
        'per_ip_hour' => /* @t */ 'Mensajes por hora desde una misma conexión (IP)',
        'message_max' => /* @t */ 'Longitud máxima de cada mensaje',
        'actions_per_conversation' => /* @t */ 'Acciones por conversación',
        'actions_per_ip_day' => /* @t */ 'Acciones por día desde una misma conexión (IP)',
        'actions_per_day' => /* @t */ 'Acciones por día en todo el sitio',
    ];
    public const INSTRUCTIONS_MAX = 4000;
    /** Herramientas que no trae la edición Community (ADR-0059). */
    private const FULL_ONLY_TOOLS = ['product_datasheet' => 'commerce', 'agenda' => 'agenda'];

    /**
     * Herramientas que ofrece un nivel en esta edición. En Community, el nivel 2 (asistente de «Mi
     * cuenta») no existe y el 1 no trae la ficha de producto ni la agenda.
     *
     * @return list<string>
     */
    public static function tools(int $level): array
    {
        if ($level === 2 && !Edition::has('commerce')) {
            return [];
        }
        return array_values(array_filter(self::TOOLS[$level] ?? [], static fn (string $t): bool => Edition::has(self::FULL_ONLY_TOOLS[$t] ?? '')));
    }

    public function __construct(
        private readonly Connection $db,
        private readonly AiService $ai,
        private readonly KnowledgeBase $kb,
        private readonly AuditTrail $audit,
        private readonly AgentNotifier $notifier,
        private readonly ?Agenda $agenda,
        private readonly CustomerAccounts $accounts,
    ) {
    }

    /**
     * Configuración de un nivel con sus valores por defecto.
     *
     * @return array{level: int, is_active: bool, collections: list<int>, tools: list<string>, instructions: string, welcome: string,
     *     name: string, contact: array{email: string, phone: string, hours: string, note: string},
     *     notify: array{email: string, telegram_chat: string, telegram_token: string}, max_turns: int, per_ip_hour: int, message_max: int,
     *     actions_per_conversation: int, actions_per_ip_day: int, actions_per_day: int}
     * notify.telegram_token va cifrado (Crypto): solo lo descifra AgentNotifier al enviar.
     */
    public function get(int $level): array
    {
        $row = $this->db->selectOne('SELECT is_active, settings FROM agent_levels WHERE level = ?', [$level]);
        $s = $row !== null ? json_decode((string) $row['settings'], true) : [];
        $s = is_array($s) ? $s : [];
        $contact = is_array($s['contact'] ?? null) ? $s['contact'] : [];
        $notify = is_array($s['notify'] ?? null) ? $s['notify'] : [];
        $out = [
            'level' => $level,
            'is_active' => $row !== null && in_array($row['is_active'], [true, 1, '1', 't'], true),
            'collections' => array_values(array_map('intval', is_array($s['collections'] ?? null) ? $s['collections'] : [])),
            'tools' => array_values(array_intersect(self::tools($level), is_array($s['tools'] ?? null) ? $s['tools'] : (self::DEFAULT_TOOLS[$level] ?? []))),
            'instructions' => is_string($s['instructions'] ?? null) ? $s['instructions'] : '',
            'welcome' => is_string($s['welcome'] ?? null) ? $s['welcome'] : '',
            'name' => is_string($s['name'] ?? null) ? $s['name'] : '',
            'contact' => ['email' => (string) ($contact['email'] ?? ''), 'phone' => (string) ($contact['phone'] ?? ''),
                'hours' => (string) ($contact['hours'] ?? ''), 'note' => (string) ($contact['note'] ?? '')],
            'notify' => ['email' => (string) ($notify['email'] ?? ''), 'telegram_chat' => (string) ($notify['telegram_chat'] ?? ''),
                'telegram_token' => (string) ($notify['telegram_token'] ?? '')],
        ];
        foreach (self::LIMITS as $key => [$min, $max, $default]) {
            $out[$key] = is_int($s[$key] ?? null) ? max($min, min($max, $s[$key])) : $default;
        }
        return $out;
    }

    /**
     * Motivos por los que un nivel no se puede activar (vacío = se puede).
     *
     * @param array<string, mixed>|null $config la que se va a guardar (por defecto, la guardada)
     * @return list<string>
     */
    public function blockers(int $level, ?array $config = null): array
    {
        if ($level === 2 && !Edition::has('commerce')) {
            return [t('No disponible en esta edición.')]; // sin «Mi cuenta» en Community (ADR-0059)
        }
        $config ??= $this->get($level);
        $use = self::USES[$level];
        $out = [];
        if ($this->ai->assigned($use) === null) {
            $out[] = t('Asigna una conexión de IA al uso «{uso}» en Ajustes → Inteligencia artificial.', ['uso' => t($this->ai->uses()[$use]['label'])]);
        } elseif (($this->ai->limits()[$use]['daily_limit'] ?? null) === null) {
            $out[] = t('Pon un tope diario al uso «{uso}» en Ajustes → Inteligencia artificial: el asistente es público.', ['uso' => t($this->ai->uses()[$use]['label'])]);
        }
        if ($config['collections'] === []) {
            $out[] = t('Elige al menos una colección de la base de conocimiento.');
        }
        if ($level === 2 && !$this->accounts->enabled()) {
            $out[] = t('Activa antes el área de cliente: la tienda, las membresías o los tickets (Ajustes → Módulos).');
        }
        return $out;
    }

    /** ¿Responde el nivel? Activo y sin motivos que lo impidan. */
    public function isAvailable(int $level): bool
    {
        return isset(self::USES[$level]) && $this->get($level)['is_active'] && $this->blockers($level) === [];
    }

    /**
     * Guarda la configuración de un nivel (desde el panel) y la audita.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input
     * @throws AgentException
     */
    public function save(array $actor, int $level, array $input, string $ip, string $ua): void
    {
        if (self::tools($level) === []) {
            throw new AgentException([t('Este nivel llegará en una entrega posterior.')], 404);
        }
        $errors = [];
        $public = [];
        foreach ($this->kb->collections() as $c) {
            if (!$c['is_internal']) {
                $public[] = (int) $c['id'];
            }
        }
        $chosen = array_values(array_unique(array_map('intval', array_filter(is_array($input['collections'] ?? null) ? $input['collections'] : [], 'is_scalar'))));
        if (array_diff($chosen, $public) !== []) {
            $errors[] = t('Las colecciones internas no se pueden usar en el asistente público.');
        }
        $tools = array_values(array_intersect(self::tools($level), is_array($input['tools'] ?? null) ? $input['tools'] : []));
        $text = static fn (string $k, int $max): string => mb_substr(trim(str_replace("\r\n", "\n", (string) ($input[$k] ?? ''))), 0, $max);
        $instructions = trim(str_replace("\r\n", "\n", (string) ($input['instructions'] ?? '')));
        if (mb_strlen($instructions) > self::INSTRUCTIONS_MAX) {
            $errors[] = t('Las instrucciones admiten como mucho {n} caracteres.', ['n' => self::INSTRUCTIONS_MAX]);
        }
        $email = trim((string) ($input['contact_email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = t('El correo de contacto no es válido.');
        }
        $before = $this->get($level);
        $notifyEmail = trim((string) ($input['notify_email'] ?? ''));
        if ($notifyEmail !== '' && filter_var($notifyEmail, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = t('El correo para los avisos no es válido.');
        }
        $chat = trim((string) ($input['telegram_chat'] ?? ''));
        if ($chat !== '' && !AgentNotifier::validTelegramChat($chat)) {
            $errors[] = t('El chat de Telegram debe ser un número (por ejemplo -1001234567890) o un canal @nombre.');
        }
        $newToken = trim((string) ($input['telegram_token'] ?? ''));
        $token = ($input['telegram_clear'] ?? '') === '1' ? '' : $before['notify']['telegram_token'];
        if ($newToken !== '') {
            if (!AgentNotifier::validTelegramToken($newToken)) {
                $errors[] = t('El token del bot de Telegram no tiene el formato de BotFather (123456:ABC…).');
            } else {
                $token = $this->notifier->encryptToken($newToken);
            }
        }
        if (in_array('notify_email', $tools, true) && $notifyEmail === '') {
            $errors[] = t('Para avisar por correo, indica la dirección del departamento.');
        }
        if (in_array('notify_telegram', $tools, true) && ($chat === '' || $token === '')) {
            $errors[] = t('Para avisar por Telegram, indica el token del bot y el chat del departamento.');
        }
        if (in_array('agenda', $tools, true) && $this->agenda?->isConfigured() !== true) {
            $errors[] = t('Para ofrecer llamadas, configura antes el horario en la agenda.');
        }
        $settings = ['collections' => $chosen, 'tools' => $tools, 'instructions' => $instructions, 'welcome' => $text('welcome', 500), 'name' => $text('name', 60),
            'contact' => ['email' => $email, 'phone' => $text('contact_phone', 40), 'hours' => $text('contact_hours', 200), 'note' => $text('contact_note', 500)],
            'notify' => ['email' => $notifyEmail, 'telegram_chat' => $chat, 'telegram_token' => $token]];
        foreach (self::LIMITS as $key => [$min, $max]) {
            $v = trim((string) ($input[$key] ?? ''));
            if (!ctype_digit($v) || (int) $v < $min || (int) $v > $max) {
                $errors[] = t('«{campo}» debe estar entre {min} y {max}.', ['campo' => t(self::LIMIT_LABELS[$key]), 'min' => $min, 'max' => $max]);
                continue;
            }
            $settings[$key] = (int) $v;
        }
        $active = ($input['is_active'] ?? '') === '1';
        if ($errors === [] && $active) {
            $errors = $this->blockers($level, $settings + ['is_active' => true]);
        }
        if ($errors !== []) {
            throw new AgentException($errors);
        }
        $actorId = isset($actor['id']) ? (int) $actor['id'] : null;
        $this->db->transaction(function () use ($level, $active, $settings, $actorId, $before, $ip, $ua): void {
            $json = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if ($this->db->selectOne('SELECT level FROM agent_levels WHERE level = ?', [$level]) === null) {
                $this->db->insert('agent_levels', ['level' => $level, 'is_active' => $active, 'settings' => $json, 'updated_by' => $actorId], 'level');
            } else {
                $this->db->execute('UPDATE agent_levels SET is_active = ' . ($active ? 'TRUE' : 'FALSE') . ', settings = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE level = ?',
                    [$json, $actorId, $level]);
            }
            $changed = [];
            foreach ($settings + ['is_active' => $active] as $k => $v) {
                if (($before[$k] ?? null) !== $v) {
                    $changed[] = $k;
                }
            }
            if ($changed !== []) {
                // Solo qué cambió: las instrucciones pueden ser largas y el contacto, datos personales.
                $this->audit->record($actorId, 'agent.level_updated', 'agent_level', (string) $level, ['changed' => $changed, 'is_active' => $active], $ip, $ua);
            }
        });
    }
}
