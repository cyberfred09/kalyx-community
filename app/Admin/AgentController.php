<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Domain\Agenda\Agenda;
use Kalyx\Domain\Agent\AgentActions;
use Kalyx\Domain\Agent\AgentContext;
use Kalyx\Domain\Agent\AgentConversations;
use Kalyx\Domain\Agent\AgentException;
use Kalyx\Domain\Agent\AgentLevels;
use Kalyx\Domain\Agent\AgentNotifier;
use Kalyx\Domain\Agent\AgentRuntime;
use Kalyx\Domain\Ai\AiService;
use Kalyx\Domain\Knowledge\KnowledgeBase;
use Kalyx\Domain\Site\SiteLanguages;

defined('KALYX_ENTRY') || exit;

/**
 * Ajustes → Asistentes de IA (v3, V3-c; ADR-0055, A8): configuración del nivel 1 (agent.configure),
 * «Probar como visitante» (sin guardar la conversación) y conversaciones (agent.conversations).
 * V3-c2: destinos de los avisos (correo y Telegram, con «Enviar prueba») y acciones de cada
 * conversación.
 * V3-e2: nivel 2 (clientes con sesión, «Mi cuenta → Asistente») en la misma página.
 */
final class AgentController
{
    private const TESTS_PER_HOUR = 120;

    public function __construct(
        private readonly AdminView $view,
        private readonly AgentLevels $levels,
        private readonly AgentConversations $conversations,
        private readonly AgentRuntime $runtime,
        private readonly AiService $ai,
        private readonly KnowledgeBase $kb,
        private readonly SiteLanguages $languages,
        private readonly RateLimiter $limiter,
        private readonly AgentNotifier $notifier,
        private readonly AgentActions $actions,
        // Sin la agenda ni el agente de desarrollo en Community (ADR-0059): null.
        private readonly ?Agenda $agenda,
        private readonly ?\Kalyx\Domain\Agent\Developer\DeveloperGate $developer,
    ) {
    }

    public function index(Request $request): Response
    {
        $config = $this->levels->get(1);
        $uses = $this->ai->uses();
        return $this->view->page($request, 'assistants/index', t('Asistentes de IA'), [
            'config' => $config,
            'config2' => $this->levels->get(2),
            // Nivel 3 (V3-f1): solo lo ve el propietario de config/app.php.
            'developer' => $this->developer?->isOwner($this->actor($request)) === true,
            'blockers2' => $this->levels->blockers(2),
            'connection2' => $this->ai->assigned('agent_l2'),
            'limits2' => $this->ai->limits()['agent_l2'] ?? ['hourly_limit' => null, 'daily_limit' => null],
            'useLabel2' => t($uses['agent_l2']['label'] ?? ''),
            'blockers' => $this->levels->blockers(1),
            'collections' => array_values(array_filter($this->kb->collections(), static fn (array $c): bool => !$c['is_internal'])),
            'connection' => $this->ai->assigned('agent_l1'),
            'limits' => $this->ai->limits()['agent_l1'] ?? ['hourly_limit' => null, 'daily_limit' => null],
            'useLabel' => t($uses['agent_l1']['label']),
            'retention' => $this->conversations->retentionDays(),
            'toolLabels' => [
                'knowledge_search' => [t('Buscar de nuevo en la base de conocimiento'), t('Si los primeros resultados no responden, el asistente prueba con otras palabras.')],
                'product_datasheet' => [t('Fichas de producto'), t('Precio, disponibilidad y variantes de un producto publicado, al momento.')],
                'contact_info' => [t('Contacto del departamento'), t('Los datos de contacto de abajo (o los del sitio, si los publicas) cuando no sabe la respuesta.')],
                'notify_email' => [t('Avisar al departamento por correo'), t('El asistente prepara un mensaje con el nombre, el contacto y lo que necesita el visitante; se envía a la dirección de abajo cuando el visitante pulsa «Enviar».')],
                'notify_telegram' => [t('Avisar al departamento por Telegram'), t('Igual, al chat de Telegram del departamento con tu bot.')],
                'agenda' => [t('Pedir una llamada'), t('Ofrece huecos libres de la agenda interna y reserva la llamada cuando el visitante pulsa «Reservar». Se avisa al departamento por los canales activos.')],
                'customer_orders' => [t('Sus pedidos y envíos'), t('Estado, total, forma de envío y número de seguimiento; con la referencia, también las líneas y el historial visible. Necesita la tienda.')],
                'customer_downloads' => [t('Sus descargas'), t('Productos digitales comprados, si ya se pueden descargar y cuántas veces lo ha hecho. Necesita la tienda.')],
                'customer_memberships' => [t('Sus membresías'), t('Plan, estado y fechas. Necesita las membresías.')],
                'customer_account' => [t('Sus datos de la cuenta'), t('Nombre, correo y si está confirmado, y un resumen de las direcciones (sin NIF ni teléfono). Solo lectura.')],
                'ticket_open' => [t('Abrir un ticket'), t('Prepara un ticket con el problema y la conversación; se abre cuando el cliente pulsa «Abrir ticket». Necesita el módulo Tickets.')],
            ],
            'mailReady' => $this->notifier->mailReady(),
            'agendaReady' => $this->agenda?->isConfigured() === true,
        ]);
    }

    public function saveLevel(Request $request): Response
    {
        $level = (int) $request->attribute('level', 0);
        try {
            $this->levels->save($this->actor($request), $level, $request->allInput(), $request->ip(), $request->userAgent());
        } catch (AgentException $e) {
            return $this->back($request, '/admin/assistants', $e->messages());
        }
        return $this->back($request, '/admin/assistants', [], t('Asistente guardado.'));
    }

    /**
     * «Probar como visitante»: un turno con la configuración guardada, sin guardar nada. El
     * historial lo guarda la página y llega en cada petición (como mucho los últimos mensajes).
     */
    public function test(Request $request): Response
    {
        $level = (int) $request->attribute('level', 0);
        $actor = $this->actor($request);
        $key = 'agent:test:' . (int) $actor['id'];
        if ($this->limiter->tooManyAttempts($key, self::TESTS_PER_HOUR)) {
            return self::json(['ok' => false, 'message' => t('Demasiadas pruebas seguidas. Inténtalo de nuevo más tarde.')], 429);
        }
        $config = $this->levels->get($level);
        $message = trim((string) (is_string($request->input('message')) ? $request->input('message') : ''));
        if ($message === '' || mb_strlen($message) > $config['message_max']) {
            return self::json(['ok' => false, 'message' => t('Escribe un mensaje de como mucho {n} caracteres.', ['n' => $config['message_max']])], 422);
        }
        $history = [];
        $raw = json_decode((string) $request->input('history', '[]'), true);
        foreach (is_array($raw) ? array_slice($raw, -AgentConversations::HISTORY) : [] as $h) {
            if (is_array($h) && in_array($h['role'] ?? null, ['user', 'assistant'], true) && is_string($h['content'] ?? null)) {
                $history[] = ['role' => $h['role'], 'content' => mb_substr($h['content'], 0, 8000)];
            }
        }
        $locale = (string) $request->input('locale', '');
        $locale = array_key_exists($locale, $this->languages->all()) ? $locale : '';
        $this->limiter->hit($key, 3600);
        $context = new AgentContext($level, $locale, $this->languages->languageOf($locale), $config, static fn (string $path): string => $request->url($path));
        try {
            $r = $this->runtime->turn($context, $history, $message, null, (int) $actor['id']);
        } catch (AgentException $e) {
            return self::json(['ok' => false, 'message' => $e->getMessage() . ($e->detail !== null ? ' (' . $e->detail . ')' : '')], $e->status());
        }
        return self::json(['ok' => true, 'text' => $r['text'], 'sources' => $r['sources'], 'tools' => $r['tools'], 'actions' => $r['actions'],
            'tokens' => ['input' => $r['input_tokens'], 'output' => $r['output_tokens']], 'model' => $r['model']]);
    }

    /** «Enviar prueba» de un canal de avisos con la configuración guardada. */
    public function notifyTest(Request $request): Response
    {
        $channel = (string) $request->input('channel', '');
        $config = $this->levels->get((int) $request->attribute('level', 0));
        $ready = $channel === 'email' ? $config['notify']['email'] !== '' : ($channel === 'telegram' && $config['notify']['telegram_chat'] !== '' && $config['notify']['telegram_token'] !== '');
        if (!$ready) {
            return $this->back($request, '/admin/assistants#avisos', [t('Guarda antes los datos de ese canal.')]);
        }
        $r = $this->notifier->send($config, t('Prueba de avisos del asistente'), t('Si lees esto, los avisos del asistente llegan bien a este destino.'), [$channel]);
        $error = $r[$channel] ?? null;
        return $this->back($request, '/admin/assistants#avisos', $error !== null ? [t('No se ha podido enviar la prueba: {motivo}', ['motivo' => $error])] : [], t('Prueba enviada.'));
    }

    public function retention(Request $request): Response
    {
        try {
            $this->conversations->setRetention($this->actor($request), $request->input('days', ''), $request->ip(), $request->userAgent());
        } catch (AgentException $e) {
            return $this->back($request, '/admin/assistants#conversaciones', $e->messages());
        }
        return $this->back($request, '/admin/assistants#conversaciones', [], t('Ajuste guardado.'));
    }

    public function conversations(Request $request): Response
    {
        $rating = (string) $request->query('rating', '');
        $page = (string) $request->query('page', '1');
        $level = (string) $request->query('level', '1') === '2' ? 2 : 1;
        return $this->view->page($request, 'assistants/conversations', t('Conversaciones de los asistentes'), [
            'list' => $this->conversations->list(['level' => $level, 'rating' => in_array($rating, ['up', 'down', 'none'], true) ? $rating : '', 'page' => ctype_digit($page) ? (int) $page : 1]),
            'rating' => $rating,
            'level' => $level,
            'retention' => $this->conversations->retentionDays(),
        ]);
    }

    public function conversation(Request $request): Response
    {
        $data = $this->conversations->view($this->id($request));
        if ($data === null) {
            throw new HttpException(404);
        }
        return $this->view->page($request, 'assistants/conversation', t('Conversación'), $data + ['actions' => $this->actions->forConversation((int) $data['conversation']['id'])]);
    }

    public function deleteConversation(Request $request): Response
    {
        $ok = $this->conversations->delete($this->actor($request), $this->id($request), $request->ip(), $request->userAgent());
        return $this->back($request, '/admin/assistants/conversations', $ok ? [] : [t('La conversación ya no existe.')], t('Conversación eliminada.'));
    }

    /** @param list<string> $errors */
    private function back(Request $request, string $path, array $errors, string $ok = ''): Response
    {
        foreach ($errors as $m) {
            $this->view->flash('fail', $m);
        }
        if ($errors === [] && $ok !== '') {
            $this->view->flash('ok', $ok);
        }
        return Response::redirect($request->url($path));
    }

    private function id(Request $request): int
    {
        $id = (string) $request->attribute('id', '');
        return ctype_digit($id) && strlen($id) <= 12 ? (int) $id : 0;
    }

    /** @return array<string, mixed> */
    private function actor(Request $request): array
    {
        return (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }

    private static function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status)->withHeader('Cache-Control', 'no-store, max-age=0');
    }
}
