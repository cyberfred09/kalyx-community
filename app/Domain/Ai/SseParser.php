<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

defined('KALYX_ENTRY') || exit;

/**
 * Lector de Server-Sent Events por trozos (v3, V3-a): los trozos de la red pueden cortar una
 * línea o un evento por cualquier sitio. Ignora los comentarios («: …», p. ej. los avisos de
 * OpenRouter) y une las líneas «data:» de un mismo evento con saltos de línea.
 */
final class SseParser
{
    private string $buffer = '';
    private string $event = '';
    /** @var list<string> */
    private array $data = [];

    /** @return list<array{event: string, data: string}> eventos completos de este trozo */
    public function feed(string $chunk): array
    {
        $this->buffer .= $chunk;
        $out = [];
        while (($pos = strpos($this->buffer, "\n")) !== false) {
            $line = rtrim(substr($this->buffer, 0, $pos), "\r");
            $this->buffer = substr($this->buffer, $pos + 1);
            $this->line($line, $out);
        }
        if (strlen($this->buffer) > 1_000_000) {
            throw new AiException(t('Respuesta inesperada del servicio de IA.'));
        }
        return $out;
    }

    /** @return list<array{event: string, data: string}> el último evento si la conexión se cerró sin línea en blanco */
    public function finish(): array
    {
        $out = [];
        if ($this->buffer !== '') {
            $this->line(rtrim($this->buffer, "\r"), $out);
            $this->buffer = '';
        }
        $this->line('', $out);
        return $out;
    }

    /** @param list<array{event: string, data: string}> $out */
    private function line(string $line, array &$out): void
    {
        if ($line === '') {
            if ($this->data !== []) {
                $out[] = ['event' => $this->event, 'data' => implode("\n", $this->data)];
            }
            $this->event = '';
            $this->data = [];
            return;
        }
        if ($line[0] === ':') {
            return;
        }
        [$field, $value] = str_contains($line, ':') ? explode(':', $line, 2) : [$line, ''];
        $value = str_starts_with($value, ' ') ? substr($value, 1) : $value;
        if ($field === 'event') {
            $this->event = $value;
        } elseif ($field === 'data') {
            $this->data[] = $value;
        }
    }
}
