<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Orígenes de los marcos externos que pinta una página (ADR-0028). Los widgets de incrustado
 * los anotan al renderizar; la respuesta los convierte en frame-src de la CSP.
 */
final class FrameSources
{
    /** @var array<string, true> */
    private array $origins = [];

    public function add(string $origin): void
    {
        if (preg_match('~^https://[a-z0-9.-]+\.[a-z]{2,}$~', $origin)) {
            $this->origins[$origin] = true;
        }
    }

    /** @return list<string> */
    public function all(): array
    {
        return array_keys($this->origins);
    }
}
