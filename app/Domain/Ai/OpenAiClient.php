<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

defined('KALYX_ENTRY') || exit;

/** OpenAI (Chat Completions, esquema JSON estricto). */
final class OpenAiClient extends OpenAiCompatibleClient
{
    public function label(): string
    {
        return 'OpenAI';
    }

    protected function url(): string
    {
        return 'https://api.openai.com/v1/chat/completions';
    }

    protected function provider(): string
    {
        return 'openai';
    }

    /** Modelo de transcripción de OpenAI (v4, V4-d2); el de la conexión es de chat. */
    public const TRANSCRIBE_MODEL = 'gpt-transcribe';

    /** Dictado (v4, V4-d2): POST /v1/audio/transcriptions en multipart, con gpt-transcribe. */
    public function transcribe(string $wav, string $language): AiResult
    {
        $boundary = '----kalyx' . bin2hex(random_bytes(12));
        $part = static fn (string $name, string $value, string $extra = ''): string => "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"{$extra}\r\n"
            . ($extra !== '' ? "Content-Type: audio/wav\r\n" : '') . "\r\n{$value}\r\n";
        $body = $part('model', self::TRANSCRIBE_MODEL) . $part('response_format', 'json') . $part('file', $wav, '; filename="dictado.wav"') . "--{$boundary}--\r\n";
        try {
            $res = $this->http->request('POST', 'https://api.openai.com/v1/audio/transcriptions',
                $this->headers() + ['Content-Type' => 'multipart/form-data; boundary=' . $boundary, 'Accept' => 'application/json'], $body);
        } catch (\Kalyx\Core\Http\HttpsException $e) {
            throw $this->unreachable($e);
        }
        if ($res['status'] !== 200) {
            throw $this->fail($res['status']);
        }
        $json = json_decode($res['body'], true, 16);
        if (!is_array($json) || !is_string($json['text'] ?? null)) {
            throw $this->unexpected();
        }
        $tokens = ($json['usage']['type'] ?? '') === 'tokens';
        return new AiResult($json['text'], $tokens ? (int) ($json['usage']['input_tokens'] ?? 0) : 0, $tokens ? (int) ($json['usage']['output_tokens'] ?? 0) : 0);
    }

    /** Embeddings (V3-b2): text-embedding-3-small recortado a 1024 dimensiones (ADR-0056). */
    public function embedModel(): ?string
    {
        return 'text-embedding-3-small';
    }

    public function embed(array $texts): array
    {
        $res = $this->post('https://api.openai.com/v1/embeddings', $this->headers(),
            ['model' => 'text-embedding-3-small', 'input' => array_values($texts), 'dimensions' => self::EMBED_DIMENSIONS, 'encoding_format' => 'float']);
        if ($res['status'] !== 200) {
            throw $this->fail($res['status']);
        }
        $data = is_array($res['json']['data'] ?? null) ? $res['json']['data'] : [];
        usort($data, static fn (mixed $a, mixed $b): int => ((int) ($a['index'] ?? 0)) <=> ((int) ($b['index'] ?? 0)));
        return ['vectors' => $this->vectors(array_map(static fn (mixed $d): mixed => is_array($d) ? ($d['embedding'] ?? null) : null, $data), count($texts)),
            'tokens' => (int) ($res['json']['usage']['prompt_tokens'] ?? 0)];
    }
}
