<?php
declare(strict_types=1);

namespace Kalyx\Core\Security;

defined('KALYX_ENTRY') || exit;

/**
 * Limitador de intentos por ventana fija, persistido en archivos con flock().
 * Sin dependencias (funciona en hosting compartido sin APCu ni Redis).
 *
 * Las claves se guardan como hash: nunca aparecen emails ni IPs en disco.
 */
final class RateLimiter
{
    public function __construct(private readonly string $directory)
    {
    }

    /** Registra un intento y devuelve el total dentro de la ventana actual. */
    public function hit(string $key, int $decaySeconds): int
    {
        return $this->mutate($key, static function (array $state) use ($decaySeconds): array {
            if ($state['reset'] <= time()) {
                $state = ['count' => 0, 'reset' => time() + $decaySeconds];
            }
            $state['count']++;
            return $state;
        })['count'];
    }

    public function attempts(string $key): int
    {
        $state = $this->read($key);
        return $state['reset'] > time() ? $state['count'] : 0;
    }

    public function tooManyAttempts(string $key, int $maxAttempts): bool
    {
        return $this->attempts($key) >= $maxAttempts;
    }

    /** Segundos hasta que la ventana se reinicia. */
    public function availableIn(string $key): int
    {
        return max(0, $this->read($key)['reset'] - time());
    }

    public function clear(string $key): void
    {
        @unlink($this->path($key));
    }

    /** @return array{count: int, reset: int} */
    private function read(string $key): array
    {
        $raw = @file_get_contents($this->path($key));
        return self::decode($raw === false ? '' : $raw);
    }

    /**
     * @param callable(array{count: int, reset: int}): array{count: int, reset: int} $change
     * @return array{count: int, reset: int}
     */
    private function mutate(string $key, callable $change): array
    {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0770, true);
        }
        $handle = @fopen($this->path($key), 'c+');
        if ($handle === false) {
            // Sin almacenamiento no se puede limitar: se registra en el log de PHP y se permite.
            error_log('[KALYX] RateLimiter: no se puede escribir en ' . $this->directory);
            return ['count' => 0, 'reset' => time()];
        }
        try {
            flock($handle, LOCK_EX);
            $state = $change(self::decode((string) stream_get_contents($handle)));
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($state));
            fflush($handle);
            return $state;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
            $this->collectGarbage();
        }
    }

    private function path(string $key): string
    {
        return $this->directory . '/' . hash('sha256', $key) . '.json';
    }

    /** @return array{count: int, reset: int} */
    private static function decode(string $raw): array
    {
        $data = json_decode($raw, true);
        return [
            'count' => is_array($data) ? (int) ($data['count'] ?? 0) : 0,
            'reset' => is_array($data) ? (int) ($data['reset'] ?? 0) : 0,
        ];
    }

    /** Borra los contadores sin actividad desde hace más de un día (tarea diaria, ADR-0034). */
    public function purgeExpired(): int
    {
        $deleted = 0;
        foreach (glob($this->directory . '/*.json') ?: [] as $file) {
            if (@filemtime($file) < time() - 86400 && @unlink($file)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    /** Limpieza probabilística (1 %), por si el planificador estuviera parado. */
    private function collectGarbage(): void
    {
        if (random_int(1, 100) === 1) {
            $this->purgeExpired();
        }
    }
}
