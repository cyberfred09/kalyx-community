<?php
declare(strict_types=1);

namespace Kalyx\Core\Support;

defined('KALYX_ENTRY') || exit;

/**
 * Logger de archivo en formato JSON Lines (un evento por línea, rotación diaria).
 */
final class Logger
{
    public function __construct(private readonly string $directory)
    {
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function log(string $level, string $message, array $context = []): void
    {
        $line = json_encode([
            'ts' => date(DATE_ATOM),
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        @file_put_contents(
            $this->directory . '/kalyx-' . date('Y-m-d') . '.log',
            $line . "\n",
            FILE_APPEND | LOCK_EX
        );
    }
}
