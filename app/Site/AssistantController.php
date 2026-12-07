<?php
declare(strict_types=1);

namespace Kalyx\Site;

use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\GuestFormToken;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Domain\Agent\AgentActions;
use Kalyx\Domain\Ai\AiException;
use Kalyx\Domain\Ai\Transcriber;
use Kalyx\Domain\Agent\AgentContext;
use Kalyx\Domain\Agent\AgentConversations;
use Kalyx\Domain\Agent\AgentException;
use Kalyx\Domain\Agent\AgentLevels;
use Kalyx\Domain\Agent\AgentRuntime;
use Kalyx\Domain\Site\SiteLanguages;

defined('KALYX_ENTRY') || exit;

/**
 * Canal público del asistente de nivel 1 (v3, V3-c; A9). Rutas con withoutSessionCsrf: sin
 * sesión ni cookies; las protege el token firmado sin sesión (GuestFormToken, propósito
 * «agent»), el límite por IP, los turnos por conversación y el tope diario del uso agent_l1.
 *
 * POST /asistente/mensajes responde por trozos (SSE) si el navegador lo pide
 * (Accept: text/event-stream) y, si no, en un único JSON (alternativa para hostings que
 * retienen la salida).
 *
 * POST /assistant/action (V3-c2): el visitante confirma o cancela una acción que propuso el
 * asistente (aviso al departamento o llamada). Solo con el identificador de la conversación.
 */
final class AssistantController
{
    public const LEVEL = 1;
    public const PURPOSE = 'agent';
    public const VOICE_PER_HOUR = 30;

    public function __construct(
        private readonly AgentLevels $levels,
        private readonly AgentRuntime $runtime,
        private readonly AgentConversations $conversations,
        private readonly GuestFormToken $tokens,
        private readonly RateLimiter $limiter,
        private readonly SiteLanguages $languages,
        private readonly AgentActions $actions,
        private readonly ?Transcriber $voice, // sin dictado en Community (ADR-0059)
    ) {
    }

    public function message(Request $request): Response
    {
        $config = $this->levels->get(self::LEVEL);
        if (!$this->levels->isAvailable(self::LEVEL)) {
            return self::json(['ok' => false, 'message' => t('El asistente no está disponible ahora mismo.')], 503);
        }
        if (!$this->tokens->valid($request->input(GuestFormToken::FIELD), self::PURPOSE)) {
            // Página abierta hace horas: un token nuevo y el navegador repite el envío. 403 y no 419:
            // algunos proxies (p. ej. Tailscale) convierten los códigos no estándar en 500.
            return self::json(['ok' => false, 'retry' => true, 'token' => $this->tokens->issue(self::PURPOSE)], 403);
        }
        $message = trim(str_replace("\r\n", "\n", (string) (is_string($request->input('message')) ? $request->input('message') : '')));
        if ($message === '' || mb_strlen($message) > $config['message_max']) {
            return self::json(['ok' => false, 'message' => t('Escribe un mensaje de como mucho {n} caracteres.', ['n' => $config['message_max']])], 422);
        }
        $ipKey = 'agent:ip:' . hash('sha256', $request->ip());
        if ($this->limiter->tooManyAttempts($ipKey, $config['per_ip_hour'])) {
            return self::json(['ok' => false, 'message' => t('Demasiados mensajes seguidos. Inténtalo de nuevo más tarde.')], 429);
        }
        $locale = (string) $request->input('locale', '');
        $locale = array_key_exists($locale, $this->languages->all()) ? $locale : '';
        $token = (string) $request->input('conversation', '');
        $conv = $token !== '' ? $this->conversations->find($token, self::LEVEL) : null;
        if ($conv !== null && (int) $conv['turns'] >= $config['max_turns']) {
            return self::json(['ok' => false, 'message' => t('Esta conversación ha llegado a su máximo de mensajes. Empieza una nueva para seguir.'), 'restart' => true], 429);
        }
        $this->limiter->hit($ipKey, 3600);
        if ($conv === null) {
            $page = (string) $request->input('page', '');
            $started = $this->conversations->start(self::LEVEL, $locale, $request->ip(), str_starts_with($page, '/') ? $page : '');
            [$token, $id, $history] = [$started['token'], $started['id'], []];
        } else {
            [$id, $history] = [(int) $conv['id'], $this->conversations->history((int) $conv['id'])];
        }
        $context = new AgentContext(self::LEVEL, $locale, $this->languages->languageOf($locale), $config, static fn (string $path): string => $request->url($path), $id);
        $run = function (?callable $onText, ?callable $onReset = null) use ($context, $history, $message, $id): array {
            try {
                $result = $this->runtime->turn($context, $history, $message, $onText, null, $onReset);
                $this->conversations->record($id, $message, $result);
                return ['ok' => true, 'text' => $result['text'], 'sources' => $result['sources'], 'actions' => $result['actions']];
            } catch (AgentException $e) {
                $this->conversations->record($id, $message, null, $e->detail ?? $e->getMessage());
                return ['ok' => false, 'message' => $e->getMessage()];
            }
        };
        if (!str_contains((string) $request->header('accept'), 'text/event-stream')) {
            $out = $run(null);
            return self::json($out + ['conversation' => $token], $out['ok'] ? 200 : 503);
        }
        return Response::stream(static function (callable $emit) use ($run, $token): void {
            ignore_user_abort(true); // si el visitante cierra, la respuesta se guarda igual
            @set_time_limit(180);
            $emit(self::event('start', ['conversation' => $token]));
            $out = $run(static function (string $delta) use ($emit): void {
                $emit(self::event('delta', ['text' => $delta]));
            }, static function () use ($emit): void {
                $emit(self::event('reset', [])); // lo mostrado era narración antes de una herramienta
            });
            $emit(self::event($out['ok'] ? 'done' : 'error', $out));
        });
    }

    /**
     * Dictado (v4, V4-d2): WAV de hasta 60 s → texto para el cuadro del mensaje (no se envía
     * solo). El audio no se guarda. Límite propio por IP, además de los del uso.
     */
    public function transcribe(Request $request): Response
    {
        if (!$this->levels->isAvailable(self::LEVEL) || $this->voice?->available() === null) {
            return self::json(['ok' => false, 'message' => t('El dictado por voz no está disponible.')], 503);
        }
        if (!$this->tokens->valid($request->input(GuestFormToken::FIELD), self::PURPOSE)) {
            return self::json(['ok' => false, 'retry' => true, 'token' => $this->tokens->issue(self::PURPOSE)], 403);
        }
        $key = 'agent:voice:ip:' . hash('sha256', $request->ip());
        if ($this->limiter->tooManyAttempts($key, self::VOICE_PER_HOUR)) {
            return self::json(['ok' => false, 'message' => t('Demasiados dictados seguidos. Inténtalo de nuevo más tarde.')], 429);
        }
        [$wav, $error] = Transcriber::fromRequest($request);
        if ($wav === null) {
            return self::json(['ok' => false, 'message' => $error], 422);
        }
        $this->limiter->hit($key, 3600);
        $locale = (string) $request->input('locale', '');
        try {
            $text = $this->voice?->transcribe($wav, array_key_exists($locale, $this->languages->all()) ? $locale : \Kalyx\Core\I18n\Translator::current()->locale(), null);
        } catch (AiException $e) {
            return self::json(['ok' => false, 'message' => $e->getMessage()], 503);
        }
        return self::json(['ok' => true, 'text' => $text]);
    }

    public function action(Request $request): Response
    {
        if (!$this->tokens->valid($request->input(GuestFormToken::FIELD), self::PURPOSE)) {
            return self::json(['ok' => false, 'retry' => true, 'token' => $this->tokens->issue(self::PURPOSE)], 403);
        }
        $id = (string) $request->input('action', '');
        if (!ctype_digit($id) || strlen($id) > 12) {
            return self::json(['ok' => false, 'message' => t('Esta acción ya no existe.')], 404);
        }
        $r = $this->actions->decide((string) $request->input('conversation', ''), self::LEVEL, (int) $id, $request->input('decision') === 'confirm',
            $request->ip(), static fn (string $path): string => $request->url($path));
        return self::json(['ok' => $r['ok'], 'status' => $r['status'], 'message' => $r['message']], $r['http']);
    }

    public function rate(Request $request): Response
    {
        if (!$this->tokens->valid($request->input(GuestFormToken::FIELD), self::PURPOSE)) {
            return self::json(['ok' => false, 'retry' => true, 'token' => $this->tokens->issue(self::PURPOSE)], 403);
        }
        $rating = (string) $request->input('rating', '');
        $ok = $this->conversations->rate((string) $request->input('conversation', ''), self::LEVEL, $rating === 'up' ? 1 : ($rating === 'down' ? -1 : 0));
        return self::json(['ok' => $ok], $ok ? 200 : 422);
    }

    private static function event(string $name, array $data): string
    {
        return 'event: ' . $name . "\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data, int $status = 200): Response
    {
        return Response::json($data, $status)->withHeader('Cache-Control', 'no-store');
    }
}
