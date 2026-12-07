<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

defined('KALYX_ENTRY') || exit;

/**
 * Claude (Messages API). anthropic-version 2026-10-21; esfuerzo medium; esquema JSON con
 * output_config.format; en Opus y Sonnet, respaldo del servidor si el modelo rechaza la
 * petición (fallbacks: "default").
 *
 * chat() (V3-a): herramientas con tool_use / tool_result. El turno del asistente se devuelve
 * tal cual llegó (bloques de razonamiento con su firma incluidos), decodificado como objetos
 * para que {} siga siendo {}. En streaming, la entrada de las herramientas llega sin esperar a
 * que esté completa (eager_input_streaming) y se valida aquí y en ToolSpec::validate(); el
 * respaldo del servidor solo se pide sin streaming.
 */
final class AnthropicClient extends ChatClient
{
    private const URL = 'https://api.anthropic.com/v1/messages';
    private const VERSION = '2026-10-21';

    public function label(): string
    {
        return 'Claude';
    }

    public function complete(string $system, string $user, ?array $schema = null): AiResult
    {
        $headers = ['x-api-key' => $this->key, 'anthropic-version' => self::VERSION];
        $output = ['effort' => 'medium'];
        if ($schema !== null) {
            $output['format'] = ['type' => 'json_schema', 'schema' => $schema];
        }
        $body = ['model' => $this->model, 'max_tokens' => 16000, 'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]], 'output_config' => $output];
        $this->fallbacks($headers, $body);
        $res = $this->post(self::URL, $headers, $body);
        if ($res['status'] !== 200) {
            throw $this->fail($res['status']);
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $stop = $json['stop_reason'] ?? null;
        if ($stop === 'refusal') {
            throw $this->refused();
        }
        if ($stop === 'max_tokens') {
            throw $this->unexpected();
        }
        foreach ($json['content'] ?? [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                return new AiResult($block['text'], (int) ($json['usage']['input_tokens'] ?? 0), (int) ($json['usage']['output_tokens'] ?? 0));
            }
        }
        throw $this->unexpected();
    }

    public function chat(string $system, array $messages, array $tools = [], ?callable $onText = null): ChatResponse
    {
        $stream = $onText !== null;
        $headers = ['x-api-key' => $this->key, 'anthropic-version' => self::VERSION];
        $body = ['model' => $this->model, 'max_tokens' => $stream ? 64000 : 16000, 'system' => $system,
            'messages' => $this->messages($messages), 'output_config' => ['effort' => 'medium']];
        if ($tools !== []) {
            $body['tools'] = array_map(static fn (ToolSpec $t): array => ['name' => $t->name, 'description' => $t->description, 'input_schema' => $t->schema]
                + ($stream ? ['eager_input_streaming' => true] : []), $tools);
        }
        if (!$stream) {
            $this->fallbacks($headers, $body);
            $res = $this->post(self::URL, $headers, $body);
            if ($res['status'] !== 200) {
                throw $this->fail($res['status']);
            }
            $raw = json_decode($res['body'], false, 64);
            if (!is_object($raw) || !is_array($raw->content ?? null)) {
                throw $this->unexpected();
            }
            $json = is_array($res['json']) ? $res['json'] : [];
            return $this->response($raw->content, (string) ($json['stop_reason'] ?? ''), (int) ($json['usage']['input_tokens'] ?? 0), (int) ($json['usage']['output_tokens'] ?? 0));
        }
        $body['stream'] = true;
        /** @var array<int, \stdClass> $blocks */
        $blocks = [];
        $partial = [];
        $in = 0;
        $out = 0;
        $stop = '';
        $this->postStream(self::URL, $headers, $body, function (string $event, string $data) use (&$blocks, &$partial, &$in, &$out, &$stop, $onText): void {
            $d = json_decode($data, false, 64);
            if (!is_object($d)) {
                return;
            }
            switch ($d->type ?? '') {
                case 'message_start':
                    $in = (int) ($d->message->usage->input_tokens ?? 0);
                    $out = (int) ($d->message->usage->output_tokens ?? 0);
                    break;
                case 'content_block_start':
                    if (is_object($d->content_block ?? null)) {
                        $blocks[(int) $d->index] = $d->content_block;
                        $partial[(int) $d->index] = '';
                    }
                    break;
                case 'content_block_delta':
                    $b = $blocks[(int) ($d->index ?? -1)] ?? null;
                    $delta = $d->delta ?? null;
                    if ($b === null || !is_object($delta)) {
                        break;
                    }
                    match ($delta->type ?? '') {
                        'text_delta' => (function () use ($b, $delta, $onText): void {
                            $b->text = ($b->text ?? '') . (string) $delta->text;
                            $onText((string) $delta->text);
                        })(),
                        'input_json_delta' => $partial[(int) $d->index] .= (string) ($delta->partial_json ?? ''),
                        'thinking_delta' => $b->thinking = ($b->thinking ?? '') . (string) ($delta->thinking ?? ''),
                        'signature_delta' => $b->signature = (string) ($delta->signature ?? ''),
                        'citations_delta' => $b->citations = [...($b->citations ?? []), $delta->citation ?? null],
                        default => null,
                    };
                    break;
                case 'content_block_stop':
                    $i = (int) ($d->index ?? -1);
                    if (isset($blocks[$i]) && ($blocks[$i]->type ?? '') === 'tool_use') {
                        $input = trim($partial[$i] ?? '') === '' ? new \stdClass() : json_decode($partial[$i], false, 32);
                        $blocks[$i]->input = is_object($input) ? $input : new \stdClass();
                        $blocks[$i]->_kalyx_invalid = !is_object($input);
                    }
                    break;
                case 'message_delta':
                    $stop = (string) ($d->delta->stop_reason ?? $stop);
                    $out = (int) ($d->usage->output_tokens ?? $out);
                    break;
                case 'error':
                    throw match ($d->error->type ?? '') {
                        'overloaded_error' => new AiException(t('{proveedor}: servicio saturado; prueba dentro de un rato.', ['proveedor' => $this->label()])),
                        'rate_limit_error' => $this->fail(429),
                        default => $this->unexpected(),
                    };
            }
        });
        ksort($blocks);
        return $this->response(array_values($blocks), $stop, $in, $out);
    }

    /** @param list<mixed> $content bloques de la respuesta, como objetos */
    private function response(array $content, string $stop, int $in, int $out): ChatResponse
    {
        if ($stop === 'refusal') {
            throw $this->refused();
        }
        $text = '';
        $calls = [];
        foreach ($content as $block) {
            if (!is_object($block)) {
                continue;
            }
            if (($block->type ?? '') === 'text' && is_string($block->text ?? null)) {
                $text .= $block->text;
            } elseif (($block->type ?? '') === 'tool_use' && is_string($block->id ?? null) && is_string($block->name ?? null)) {
                $invalid = (bool) ($block->_kalyx_invalid ?? false);
                unset($block->_kalyx_invalid);
                $calls[] = $invalid ? new ToolCall($block->id, $block->name, [], 'INVALID_JSON')
                    : ToolCall::fromJson($block->id, $block->name, (string) json_encode($block->input ?? new \stdClass()));
            }
        }
        $reason = match (true) {
            $stop === 'max_tokens' => 'max_tokens',
            $calls !== [] => 'tool_use',
            default => 'end',
        };
        return new ChatResponse($text, $calls, $reason, $in, $out, 'anthropic', $content);
    }

    /**
     * @param list<ChatMessage> $messages
     * @return list<array<string, mixed>>
     */
    private function messages(array $messages): array
    {
        $out = [];
        foreach ($messages as $m) {
            if ($m->role === 'user' && $m->documents !== []) { // los archivos antes de la instrucción
                $content = array_map(static fn (array $d): array => ['type' => str_starts_with($d['media_type'], 'image/') ? 'image' : 'document',
                    'source' => ['type' => 'base64', 'media_type' => $d['media_type'], 'data' => base64_encode($d['data'])]], $m->documents);
                $content[] = ['type' => 'text', 'text' => $m->text];
                $out[] = ['role' => 'user', 'content' => $content];
            } elseif ($m->role === 'user') {
                $out[] = ['role' => 'user', 'content' => $m->text];
            } elseif ($m->role === 'tool') {
                $out[] = ['role' => 'user', 'content' => array_map(static fn (array $r): array => ['type' => 'tool_result', 'tool_use_id' => $r['id'], 'content' => $r['content']]
                    + ($r['error'] ? ['is_error' => true] : []), $m->results)];
            } elseif ($m->provider === 'anthropic' && $m->native !== []) {
                $out[] = ['role' => 'assistant', 'content' => $m->native]; // tal cual: los bloques de razonamiento no se tocan
            } else {
                $blocks = $m->text !== '' ? [['type' => 'text', 'text' => $m->text]] : [];
                foreach ($m->toolCalls as $c) {
                    $blocks[] = ['type' => 'tool_use', 'id' => $c->id, 'name' => $c->name, 'input' => $c->input === [] ? new \stdClass() : $c->input];
                }
                if ($blocks !== []) {
                    $out[] = ['role' => 'assistant', 'content' => $blocks];
                }
            }
        }
        return $out;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $body
     */
    private function fallbacks(array &$headers, array &$body): void
    {
        if ($this->model !== 'claude-haiku-5-5') {
            $headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
            $body['fallbacks'] = 'default';
        }
    }
}
