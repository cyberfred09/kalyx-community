<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

defined('KALYX_ENTRY') || exit;

/**
 * Mensaje de una conversación, independiente del proveedor (v3, V3-a): del usuario, del
 * asistente (con sus llamadas a herramientas y, si es del mismo proveedor, su contenido
 * original) o con los resultados de las herramientas. Cada cliente lo traduce a su formato.
 */
final class ChatMessage
{
    /**
     * @param list<ToolCall> $toolCalls
     * @param list<array{id: string, content: string, error: bool}> $results
     * @param array<mixed> $native
     * @param list<array{media_type: string, data: string, name?: string}> $documents adjuntos del usuario (PDF o imágenes, en bruto)
     */
    private function __construct(
        public readonly string $role,
        public readonly string $text,
        public readonly array $toolCalls = [],
        public readonly array $results = [],
        public readonly string $provider = '',
        public readonly array $native = [],
        public readonly array $documents = [],
    ) {
    }

    public static function user(string $text): self
    {
        return new self('user', $text);
    }

    /**
     * Mensaje con un PDF adjunto (v3, V3-b): solo lo admiten los proveedores con
     * AiCatalog::readsPdf(); los demás lanzan AiException.
     */
    public static function userWithPdf(string $text, string $pdf): self
    {
        return new self('user', $text, [], [], '', [], [['media_type' => 'application/pdf', 'data' => $pdf]]);
    }

    /**
     * Mensaje con archivos adjuntos (v4, V4-d: OCR): imágenes (AiCatalog::IMAGE_TYPES) y PDF.
     * Cada cliente los traduce a su formato; los PDF solo a los proveedores con
     * AiCatalog::ocrPdf() (los demás lanzan AiException).
     *
     * @param list<array{media_type: string, data: string, name?: string}> $files
     */
    public static function userWithFiles(string $text, array $files): self
    {
        return new self('user', $text, [], [], '', [], $files);
    }

    /** El turno del asistente tal como llegó (para devolverlo igual en la siguiente petición). */
    public static function assistant(ChatResponse $response): self
    {
        return new self('assistant', $response->text, $response->toolCalls, [], $response->provider, $response->native);
    }

    /** Un turno anterior del asistente guardado solo como texto (sin herramientas). */
    public static function assistantText(string $text): self
    {
        return new self('assistant', $text);
    }

    /** @param list<array{id: string, content: string, error: bool}> $results uno por cada ToolCall del turno anterior */
    public static function toolResults(array $results): self
    {
        return new self('tool', '', [], $results);
    }
}
