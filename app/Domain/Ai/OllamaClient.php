<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

use Kalyx\Core\Http\HttpsClient;

defined('KALYX_ENTRY') || exit;

/**
 * Ollama (v3, V3-a): modelos en un servidor propio, gratis. La dirección es el origen que el
 * administrador del servidor escribe en config/app.php (`ai.ollama_url`), nunca el panel; la
 * clave es opcional (por si hay un proxy con autenticación delante).
 */
final class OllamaClient extends OpenAiCompatibleClient
{
    public function __construct(HttpsClient $http, string $key, string $model, private readonly string $origin)
    {
        parent::__construct($http, $key, $model);
    }

    public function label(): string
    {
        return 'Ollama';
    }

    protected function url(): string
    {
        return rtrim($this->origin, '/') . '/v1/chat/completions';
    }

    protected function provider(): string
    {
        return 'ollama';
    }

    /** Embeddings (V3-b2): bge-m3 (1024 dimensiones, multilingüe). En el servidor: ollama pull bge-m3. */
    public const EMBED_MODEL = 'bge-m3';

    public function embedModel(): ?string
    {
        return self::EMBED_MODEL;
    }

    public function embed(array $texts): array
    {
        $res = $this->post(rtrim($this->origin, '/') . '/api/embed', $this->headers(), ['model' => self::EMBED_MODEL, 'input' => array_values($texts), 'truncate' => true]);
        if ($res['status'] === 404) {
            throw new \Kalyx\Domain\Ai\AiException(t('Ollama no tiene el modelo de embeddings: ejecuta «ollama pull {modelo}» en su servidor.', ['modelo' => self::EMBED_MODEL]));
        }
        if ($res['status'] !== 200) {
            throw $this->fail($res['status']);
        }
        return ['vectors' => $this->vectors($res['json']['embeddings'] ?? null, count($texts)), 'tokens' => (int) ($res['json']['prompt_eval_count'] ?? 0)];
    }
}
