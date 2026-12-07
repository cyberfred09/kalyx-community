<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

defined('KALYX_ENTRY') || exit;

/** Error de la base de conocimiento con mensajes para el usuario (ya traducidos) y estado HTTP. */
final class KnowledgeException extends \RuntimeException
{
    /** Sin motivo especial. */
    public const GENERIC = '';
    /** PDF sin texto que leer (escaneado o fuentes sin tabla): se puede convertir con IA. */
    public const PDF_NO_TEXT = 'pdf_no_text';

    /** @param list<string> $messages */
    public function __construct(private readonly array $messages, private readonly int $status = 422, public readonly string $reason = self::GENERIC)
    {
        parent::__construct(implode(' ', $messages));
    }

    /** @return list<string> */
    public function messages(): array
    {
        return $this->messages;
    }

    public function status(): int
    {
        return $this->status;
    }
}
