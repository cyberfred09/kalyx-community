<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\RateLimiter;

defined('KALYX_ENTRY') || exit;

/**
 * El cliente que recibe una funcionalidad (ADR-0045, IA5): antes de cada petición comprueba los
 * límites de su uso (por hora y usuario, y tope diario del sitio) y, después, suma el consumo
 * del día (peticiones y fichas, sin contenido). Al llegar a un límite no se llama al proveedor.
 */
final class UseClient
{
    public function __construct(
        private readonly ChatClient $client,
        private readonly Connection $db,
        private readonly RateLimiter $limiter,
        private readonly string $useKey,
        private readonly int $connectionId,
        private readonly ?int $hourlyLimit,
        private readonly ?int $dailyLimit,
        private readonly string $useLabel,
        private readonly ?int $userId = null,
    ) {
    }

    public function label(): string
    {
        return $this->client->label();
    }

    /** @param array<string, mixed>|null $schema */
    public function complete(string $system, string $user, ?array $schema = null): AiResult
    {
        $this->guard();
        try {
            $result = $this->client->complete($system, $user, $schema);
        } catch (AiException $e) {
            $this->record(0, 0); // la petición cuenta aunque falle (el proveedor puede cobrarla)
            throw $e;
        }
        $this->record($result->inputTokens, $result->outputTokens);
        return $result;
    }

    /**
     * Un turno de conversación (v3, V3-a) con los mismos límites y el mismo registro de consumo:
     * cada llamada al modelo (cada vuelta del bucle de herramientas) cuenta como una petición.
     *
     * @param list<ChatMessage> $messages
     * @param list<ToolSpec> $tools
     * @param (callable(string): void)|null $onText
     */
    public function chat(string $system, array $messages, array $tools = [], ?callable $onText = null): ChatResponse
    {
        $this->guard();
        try {
            $response = $this->client->chat($system, $messages, $tools, $onText);
        } catch (AiException $e) {
            $this->record(0, 0);
            throw $e;
        }
        $this->record($response->inputTokens, $response->outputTokens);
        return $response;
    }

    /** Dictado (v4, V4-d2) con los límites y el registro del uso. @throws AiException */
    public function transcribe(string $wav, string $language): AiResult
    {
        $this->guard();
        try {
            $r = $this->client->transcribe($wav, $language);
        } catch (AiException $e) {
            $this->record(0, 0);
            throw $e;
        }
        $this->record($r->inputTokens, $r->outputTokens);
        return $r;
    }

    /** @return string|null proveedor:modelo de embeddings (V3-b2), o null si la conexión no ofrece */
    public function embedModel(): ?string
    {
        $m = $this->client->embedModel();
        return $m === null ? null : $m . '@' . ChatClient::EMBED_DIMENSIONS;
    }

    /**
     * Embeddings con los límites y el registro del uso: cada lote cuenta como una petición.
     *
     * @param list<string> $texts
     * @return array{vectors: list<list<float>>, tokens: int}
     */
    public function embed(array $texts): array
    {
        $this->guard();
        try {
            $r = $this->client->embed($texts);
        } catch (AiException $e) {
            $this->record(0, 0);
            throw $e;
        }
        $this->record($r['tokens'], 0);
        return $r;
    }

    /** Límites del uso: por hora y usuario, y tope diario del sitio. @throws AiException */
    private function guard(): void
    {
        $hourKey = 'ai:use:' . $this->useKey . ':user:' . ($this->userId ?? 0);
        if ($this->hourlyLimit !== null && $this->userId !== null && $this->limiter->tooManyAttempts($hourKey, $this->hourlyLimit)) {
            throw new AiException(t('Límite de {n} peticiones por hora de «{uso}» alcanzado. Se cambia en Ajustes → Inteligencia artificial.', ['n' => $this->hourlyLimit, 'uso' => $this->useLabel]));
        }
        if ($this->dailyLimit !== null && $this->today() >= $this->dailyLimit) {
            throw new AiException(t('Límite diario de {n} peticiones de «{uso}» alcanzado. Se cambia en Ajustes → Inteligencia artificial.', ['n' => $this->dailyLimit, 'uso' => $this->useLabel]));
        }
        if ($this->userId !== null) {
            $this->limiter->hit($hourKey, 3600);
        }
    }

    private function today(): int
    {
        return (int) $this->db->scalar('SELECT COALESCE(SUM(requests), 0) FROM ai_usage_daily WHERE day = ? AND use_key = ?', [gmdate('Y-m-d'), $this->useKey]);
    }

    /** Suma una petición al día de hoy (UTC). Insertar o, si ya existe la fila, incrementar. */
    private function record(int $in, int $out): void
    {
        $key = [gmdate('Y-m-d'), $this->useKey, $this->connectionId];
        $sql = 'UPDATE ai_usage_daily SET requests = requests + 1, input_tokens = input_tokens + ?, output_tokens = output_tokens + ? WHERE day = ? AND use_key = ? AND connection_id = ?';
        if ($this->db->execute($sql, [$in, $out, ...$key]) > 0) {
            return;
        }
        try {
            $this->db->execute('INSERT INTO ai_usage_daily (day, use_key, connection_id, requests, input_tokens, output_tokens) VALUES (?, ?, ?, 1, ?, ?)', [...$key, $in, $out]);
        } catch (\Throwable) {
            $this->db->execute($sql, [$in, $out, ...$key]); // otra petición la creó a la vez
        }
    }
}
