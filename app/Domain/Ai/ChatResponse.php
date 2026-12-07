<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

defined('KALYX_ENTRY') || exit;

/**
 * Respuesta de un turno de conversación (v3, V3-a): texto, herramientas pedidas, por qué paró
 * («end», «tool_use» o «max_tokens»), fichas y el contenido tal como lo dio el proveedor
 * ($native), que se le devuelve igual en el turno siguiente (Claude exige devolver sus bloques
 * de razonamiento sin tocar; Gemini, sus firmas en las llamadas a herramientas).
 */
final class ChatResponse
{
    /**
     * @param list<ToolCall> $toolCalls
     * @param array<mixed> $native
     */
    public function __construct(
        public readonly string $text,
        public readonly array $toolCalls,
        public readonly string $stop,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly string $provider,
        public readonly array $native = [],
    ) {
    }
}
