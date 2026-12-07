<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

defined('KALYX_ENTRY') || exit;

/** Respuesta de un modelo: el texto y las fichas usadas (para el registro de consumo). */
final class AiResult
{
    public function __construct(
        public readonly string $text,
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
    ) {
    }
}
