<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

defined('KALYX_ENTRY') || exit;

/**
 * Proveedores con la API de Chat Completions de OpenAI (v3, V3-a): OpenAI, Gemini (su capa
 * compatible), OpenRouter y Ollama. Cambian la dirección, la autenticación y si piden el
 * consumo al final del streaming.
 *
 * Herramientas: «tools» de tipo function y mensajes «tool». Las llamadas del asistente se
 * devuelven tal cual llegaron ($native['tool_calls']): Gemini exige reenviar sus firmas.
 */
abstract class OpenAiCompatibleClient extends ChatClient
{
    abstract protected function url(): string;

    /** ¿Admite stream_options.include_usage? (si no, el consumo puede llegar igual o quedar en 0) */
    protected function streamUsage(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    protected function headers(): array
    {
        return $this->key !== '' ? ['Authorization' => 'Bearer ' . $this->key] : [];
    }

    public function complete(string $system, string $user, ?array $schema = null): AiResult
    {
        $body = ['model' => $this->model, 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]];
        if ($schema !== null) {
            $body['response_format'] = ['type' => 'json_schema', 'json_schema' => ['name' => 'result', 'strict' => true, 'schema' => $schema]];
        }
        $res = $this->post($this->url(), $this->headers(), $body);
        if ($res['status'] !== 200) {
            throw $this->fail($res['status']);
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $msg = $json['choices'][0]['message'] ?? null;
        if (!is_array($msg) || is_string($msg['refusal'] ?? null)) {
            throw $this->refused();
        }
        if (!is_string($msg['content'] ?? null)) {
            throw $this->unexpected();
        }
        return new AiResult($msg['content'], (int) ($json['usage']['prompt_tokens'] ?? 0), (int) ($json['usage']['completion_tokens'] ?? 0));
    }

    public function chat(string $system, array $messages, array $tools = [], ?callable $onText = null): ChatResponse
    {
        $body = ['model' => $this->model, 'messages' => $this->messages($system, $messages)];
        if ($tools !== []) {
            $body['tools'] = array_map(static fn (ToolSpec $t): array => ['type' => 'function',
                'function' => ['name' => $t->name, 'description' => $t->description, 'parameters' => $t->schema]], $tools);
        }
        if ($onText === null) {
            $res = $this->post($this->url(), $this->headers(), $body);
            if ($res['status'] !== 200) {
                throw $this->fail($res['status']);
            }
            $json = is_array($res['json']) ? $res['json'] : [];
            $msg = $json['choices'][0]['message'] ?? null;
            if (!is_array($msg)) {
                throw $this->unexpected();
            }
            if (is_string($msg['refusal'] ?? null)) {
                throw $this->refused();
            }
            $raw = json_decode($res['body'], false, 64);
            $rawCalls = is_object($raw) ? ($raw->choices[0]->message->tool_calls ?? []) : [];
            return $this->response(is_string($msg['content'] ?? null) ? $msg['content'] : '', is_array($rawCalls) ? $rawCalls : [],
                (string) ($json['choices'][0]['finish_reason'] ?? ''), (int) ($json['usage']['prompt_tokens'] ?? 0), (int) ($json['usage']['completion_tokens'] ?? 0));
        }
        $body['stream'] = true;
        if ($this->streamUsage()) {
            $body['stream_options'] = ['include_usage' => true];
        }
        $text = '';
        $calls = [];
        $finish = '';
        $refusal = false;
        $in = 0;
        $out = 0;
        $this->postStream($this->url(), $this->headers(), $body, function (string $event, string $data) use (&$text, &$calls, &$finish, &$refusal, &$in, &$out, $onText): void {
            if (trim($data) === '[DONE]') {
                return;
            }
            $d = json_decode($data, true, 64);
            if (!is_array($d)) {
                return;
            }
            if (isset($d['error'])) {
                throw $this->fail((int) ($d['error']['code'] ?? 0) ?: 500);
            }
            if (is_array($d['usage'] ?? null)) {
                $in = (int) ($d['usage']['prompt_tokens'] ?? $in);
                $out = (int) ($d['usage']['completion_tokens'] ?? $out);
            }
            $choice = $d['choices'][0] ?? null;
            if (!is_array($choice)) {
                return;
            }
            $delta = is_array($choice['delta'] ?? null) ? $choice['delta'] : [];
            if (is_string($delta['content'] ?? null) && $delta['content'] !== '') {
                $text .= $delta['content'];
                $onText($delta['content']);
            }
            if (is_string($delta['refusal'] ?? null) && $delta['refusal'] !== '') {
                $refusal = true;
            }
            foreach (is_array($delta['tool_calls'] ?? null) ? $delta['tool_calls'] : [] as $pos => $tc) {
                if (!is_array($tc)) {
                    continue;
                }
                $i = (int) ($tc['index'] ?? $pos);
                $calls[$i] ??= ['id' => '', 'type' => 'function', 'function' => ['name' => '', 'arguments' => '']];
                foreach ($tc as $k => $v) {
                    if ($k === 'index') {
                        continue;
                    }
                    if ($k === 'function' && is_array($v)) {
                        $calls[$i]['function']['name'] .= is_string($v['name'] ?? null) ? $v['name'] : '';
                        $calls[$i]['function']['arguments'] .= is_string($v['arguments'] ?? null) ? $v['arguments'] : (is_array($v['arguments'] ?? null) ? (string) json_encode($v['arguments']) : '');
                    } elseif ($v !== null && $v !== '') {
                        $calls[$i][$k] = $v; // id, type y lo propio del proveedor (firmas de Gemini…)
                    }
                }
            }
            if (is_string($choice['finish_reason'] ?? null)) {
                $finish = $choice['finish_reason'];
            }
        });
        if ($refusal) {
            throw $this->refused();
        }
        ksort($calls);
        $raw = json_decode((string) json_encode(array_values($calls)), false, 64);
        return $this->response($text, is_array($raw) ? $raw : [], $finish, $in, $out);
    }

    /** @param list<mixed> $rawCalls llamadas a herramientas tal como llegaron (objetos) */
    private function response(string $text, array $rawCalls, string $finish, int $in, int $out): ChatResponse
    {
        if ($finish === 'content_filter') {
            throw $this->refused();
        }
        $calls = [];
        foreach ($rawCalls as $n => $rc) {
            if (!is_object($rc) || !is_object($rc->function ?? null) || !is_string($rc->function->name ?? null) || $rc->function->name === '') {
                continue;
            }
            if (!is_string($rc->id ?? null) || $rc->id === '') {
                $rc->id = 'call_' . $n; // Ollama y algunos modelos de OpenRouter no siempre dan id
            }
            $args = $rc->function->arguments ?? '';
            $calls[] = ToolCall::fromJson($rc->id, $rc->function->name, is_string($args) ? $args : (string) json_encode($args));
        }
        $reason = match (true) {
            $finish === 'length' => 'max_tokens',
            $calls !== [] => 'tool_use',
            default => 'end',
        };
        return new ChatResponse($text, $calls, $reason, $in, $out, $this->provider(), $calls !== [] ? ['tool_calls' => $rawCalls] : []);
    }

    abstract protected function provider(): string;

    /**
     * Dictado (v4, V4-d2) por Chat Completions con una parte «input_audio» en WAV: así lo
     * documentan Gemini (capa compatible) y OpenRouter. OpenAI usa su API de transcripción
     * (OpenAiClient) y Ollama no admite audio.
     */
    public function transcribe(string $wav, string $language): AiResult
    {
        if (!AiCatalog::transcribes($this->provider())) {
            return parent::transcribe($wav, $language);
        }
        $body = ['model' => $this->model, 'messages' => [
            ['role' => 'system', 'content' => Transcriber::instruction($language)],
            ['role' => 'user', 'content' => [['type' => 'input_audio', 'input_audio' => ['data' => base64_encode($wav), 'format' => 'wav']], ['type' => 'text', 'text' => 'Transcribe el audio.']]],
        ]];
        $res = $this->post($this->url(), $this->headers(), $body);
        if ($res['status'] !== 200) {
            throw $this->fail($res['status']);
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $text = $json['choices'][0]['message']['content'] ?? null;
        if (!is_string($text)) {
            throw $this->unexpected();
        }
        return new AiResult($text, (int) ($json['usage']['prompt_tokens'] ?? 0), (int) ($json['usage']['completion_tokens'] ?? 0));
    }

    /**
     * Un archivo adjunto (v4, V4-d): imagen como «image_url» con data URL; PDF como parte «file»
     * solo donde está documentado (AiCatalog::ocrPdf).
     *
     * @param array{media_type: string, data: string, name?: string} $d
     * @return array<string, mixed>
     */
    private function filePart(array $d): array
    {
        $url = 'data:' . $d['media_type'] . ';base64,' . base64_encode($d['data']);
        if (in_array($d['media_type'], AiCatalog::IMAGE_TYPES, true)) {
            return ['type' => 'image_url', 'image_url' => ['url' => $url]];
        }
        if ($d['media_type'] === 'application/pdf' && AiCatalog::ocrPdf($this->provider())) {
            return ['type' => 'file', 'file' => ['filename' => $d['name'] ?? 'documento.pdf', 'file_data' => $url]];
        }
        throw new AiException(t('{proveedor} no admite documentos PDF en KALYX: usa una conexión de Claude, OpenAI u OpenRouter, o envía las páginas como imágenes.', ['proveedor' => $this->label()]));
    }

    /**
     * @param list<ChatMessage> $messages
     * @return list<array<string, mixed>>
     */
    private function messages(string $system, array $messages): array
    {
        $out = [['role' => 'system', 'content' => $system]];
        foreach ($messages as $m) {
            if ($m->role === 'user' && $m->documents !== []) {
                $out[] = ['role' => 'user', 'content' => [...array_map(fn (array $d): array => $this->filePart($d), $m->documents), ['type' => 'text', 'text' => $m->text]]];
            } elseif ($m->role === 'user') {
                $out[] = ['role' => 'user', 'content' => $m->text];
            } elseif ($m->role === 'tool') {
                foreach ($m->results as $r) {
                    $out[] = ['role' => 'tool', 'tool_call_id' => $r['id'], 'content' => ($r['error'] ? 'ERROR: ' : '') . $r['content']];
                }
            } else {
                $msg = ['role' => 'assistant', 'content' => $m->text !== '' ? $m->text : null];
                if ($m->provider === $this->provider() && is_array($m->native['tool_calls'] ?? null) && $m->native['tool_calls'] !== []) {
                    $msg['tool_calls'] = $m->native['tool_calls'];
                } elseif ($m->toolCalls !== []) {
                    $msg['tool_calls'] = array_map(static fn (ToolCall $c): array => ['id' => $c->id, 'type' => 'function',
                        'function' => ['name' => $c->name, 'arguments' => (string) json_encode($c->input === [] ? new \stdClass() : $c->input, JSON_UNESCAPED_UNICODE)]], $m->toolCalls);
                }
                if ($msg['content'] !== null || isset($msg['tool_calls'])) {
                    $out[] = $msg;
                }
            }
        }
        return $out;
    }
}
