<?php
declare(strict_types=1);

namespace Kalyx\Core;

defined('KALYX_ENTRY') || exit;

/**
 * Autoloader PSR-4 nativo (sin Composer).
 */
final class Autoloader
{
    /** @var array<string, string> prefijo de namespace => directorio base */
    private array $prefixes = [];

    public function addNamespace(string $prefix, string $baseDir): void
    {
        $this->prefixes[trim($prefix, '\\') . '\\'] = rtrim($baseDir, '/') . '/';
        // El prefijo más largo gana (Kalyx\\Installer antes que Kalyx).
        uksort($this->prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
    }

    public function register(): void
    {
        spl_autoload_register([$this, 'load']);
    }

    public function load(string $class): void
    {
        foreach ($this->prefixes as $prefix => $baseDir) {
            if (!str_starts_with($class, $prefix)) {
                continue;
            }
            $file = $baseDir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
}
