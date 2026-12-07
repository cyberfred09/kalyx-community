<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

use Kalyx\Core\Http\HttpsClient;
use Kalyx\Core\Http\HttpsException;

defined('KALYX_ENTRY') || exit;

/**
 * Cliente de un proveedor de IA (ADR-0045, IA4): una instrucción fija (system), el contenido
 * aparte (user, siempre tratado como dato por quien llama) y, si se pide, un esquema JSON que
 * la respuesta debe cumplir. HTTP directo con HttpsClient: sin dependencias.
 *
 * v3 (V3-a, ADR-0055): chat() mantiene una conversación con herramientas (ToolSpec) y, si se
 * pasa $onText, la recibe en streaming (SSE) y va entregando el texto según llega.
 */
abstract class ChatClient
{
    public function __construct(protected readonly HttpsClient $http, protected readonly string $key, protected readonly string $model)
    {
    }

    abstract public function label(): string;

    /** @param array<string, mixed>|null $schema */
    abstract public function complete(string $system, string $user, ?array $schema = null): AiResult;

    /**
     * Un turno de conversación. Las herramientas pedidas no se ejecutan aquí: vuelven en
     * ChatResponse::$toolCalls para quien las controla (AgentRuntime, V3-c).
     *
     * @param list<ChatMessage> $messages
     * @param list<ToolSpec> $tools
     * @param (callable(string): void)|null $onText con él, streaming: recibe cada trozo de texto
     * @throws AiException
     */
    abstract public function chat(string $system, array $messages, array $tools = [], ?callable $onText = null): ChatResponse;

    /**
     * Audio a texto (v4, V4-d2: dictado). $wav: WAV PCM de 16 bits, mono y 16 kHz, ya validado
     * (Transcriber). Los proveedores sin audio en KALYX lanzan AiException.
     *
     * @throws AiException
     */
    public function transcribe(string $wav, string $language): AiResult
    {
        throw new AiException(t('{proveedor} no pasa audio a texto en KALYX: usa una conexión de OpenAI, Gemini u OpenRouter.', ['proveedor' => $this->label()]));
    }

    /** Dimensión de los vectores de la base de conocimiento (ADR-0056). */
    public const EMBED_DIMENSIONS = 1024;

    /** Modelo de embeddings de este proveedor (v3, V3-b2), o null si no ofrece. */
    public function embedModel(): ?string
    {
        return null;
    }

    /**
     * Embeddings de varios textos, normalizados (longitud 1) y de EMBED_DIMENSIONS.
     *
     * @param list<string> $texts
     * @return array{vectors: list<list<float>>, tokens: int}
     * @throws AiException
     */
    public function embed(array $texts): array
    {
        throw new AiException(t('{proveedor} no ofrece embeddings: usa una conexión de OpenAI u Ollama.', ['proveedor' => $this->label()]));
    }

    /**
     * Comprueba y normaliza los vectores de una respuesta de embeddings.
     *
     * @param mixed $vectors
     * @return list<list<float>>
     */
    protected function vectors(mixed $vectors, int $expected): array
    {
        if (!is_array($vectors) || count($vectors) !== $expected) {
            throw $this->unexpected();
        }
        $out = [];
        foreach ($vectors as $v) {
            if (!is_array($v) || count($v) !== self::EMBED_DIMENSIONS) {
                throw new AiException(t('El modelo de embeddings de {proveedor} no da vectores de {n} dimensiones.', ['proveedor' => $this->label(), 'n' => self::EMBED_DIMENSIONS]));
            }
            $v = array_map('floatval', array_values($v));
            $norm = sqrt(array_sum(array_map(static fn (float $x): float => $x * $x, $v)));
            if ($norm <= 0.0) {
                throw $this->unexpected();
            }
            $out[] = array_map(static fn (float $x): float => $x / $norm, $v);
        }
        return $out;
    }

    /** @param string $baseUrl solo Ollama: el origen del archivo de configuración */
    public static function for(string $provider, HttpsClient $http, string $key, string $model, string $baseUrl = ''): self
    {
        return match ($provider) {
            'anthropic' => new AnthropicClient($http, $key, $model),
            'openai' => new OpenAiClient($http, $key, $model),
            'gemini' => new GeminiClient($http, $key, $model),
            'openrouter' => new OpenRouterClient($http, $key, $model),
            'ollama' => $baseUrl !== '' ? new OllamaClient($http, $key, $model, $baseUrl) : throw new AiException(t('Ollama no está configurado en este servidor (ai.ollama_url en config/app.php).')),
            default => throw new AiException(t('Proveedor no válido.')),
        };
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, json: mixed, body: string}
     */
    protected function post(string $url, array $headers, array $body): array
    {
        $headers += ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        try {
            $res = $this->http->request('POST', $url, $headers, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        } catch (HttpsException $e) {
            throw $this->unreachable($e);
        }
        return ['status' => $res['status'], 'json' => json_decode($res['body'], true, 64), 'body' => $res['body']];
    }

    /**
     * Petición en streaming: cada evento SSE completo va a $onEvent (datos en bruto). Con un
     * estado que no es 2xx, lanza el error del proveedor.
     *
     * @param array<string, string> $headers
     * @param callable(string, string): void $onEvent (evento, datos)
     */
    protected function postStream(string $url, array $headers, array $body, callable $onEvent): void
    {
        $headers += ['Content-Type' => 'application/json', 'Accept' => 'text/event-stream'];
        $parser = new SseParser();
        try {
            $res = $this->http->stream('POST', $url, $headers, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                static function (string $chunk) use ($parser, $onEvent): void {
                    foreach ($parser->feed($chunk) as $ev) {
                        $onEvent($ev['event'], $ev['data']);
                    }
                });
        } catch (HttpsException $e) {
            throw $this->unreachable($e);
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw $this->fail($res['status']);
        }
        foreach ($parser->finish() as $ev) {
            $onEvent($ev['event'], $ev['data']);
        }
    }

    protected function unreachable(HttpsException $e): AiException
    {
        return new AiException(t('No se pudo conectar con el servicio de IA ({detalle}). Puede que el hosting bloquee las conexiones salientes.', ['detalle' => $e->getMessage()]));
    }

    protected function fail(int $status): AiException
    {
        $label = $this->label();
        return new AiException(match (true) {
            $status === 401 || $status === 403 => t('{proveedor} rechaza la clave: revísala en la configuración.', ['proveedor' => $label]),
            $status === 429 => t('{proveedor}: demasiadas peticiones; prueba dentro de un rato.', ['proveedor' => $label]),
            default => t('{proveedor} respondió con un error ({codigo}).', ['proveedor' => $label, 'codigo' => $status]),
        });
    }

    protected function unexpected(): AiException
    {
        return new AiException(t('Respuesta inesperada de {proveedor}.', ['proveedor' => $this->label()]));
    }

    protected function refused(): AiException
    {
        return new AiException(t('{proveedor} no ha querido responder a esta petición.', ['proveedor' => $this->label()]));
    }
}
