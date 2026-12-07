<?php
declare(strict_types=1);

namespace Kalyx\Domain\Theme;

defined('KALYX_ENTRY') || exit;

/** Fichas de tema no válidas o una operación no permitida, con los mensajes para el usuario. */
final class ThemeException extends \RuntimeException
{
    /** @param list<string> $messages */
    public function __construct(private readonly array $messages)
    {
        parent::__construct(implode(' ', $messages));
    }

    /** @return list<string> */
    public function messages(): array
    {
        return $this->messages;
    }
}
