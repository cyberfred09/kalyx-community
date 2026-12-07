<?php
declare(strict_types=1);

namespace Kalyx\Core\Http;

use Closure;

defined('KALYX_ENTRY') || exit;

/**
 * Circuit breaker por destino (v4, V4-e2, [B6]): tras THRESHOLD fallos seguidos (sin conexión,
 * tiempo agotado o 5xx) el circuito se abre y no se llama al destino durante un tiempo que se
 * duplica en cada apertura seguida (COOLDOWN … MAX_COOLDOWN). Pasado ese tiempo deja pasar una
 * sola llamada de prueba (semiabierto): si va bien se cierra; si falla, se vuelve a abrir.
 *
 * Persistido en archivos con flock(), como RateLimiter: funciona en hosting compartido y entre
 * peticiones. Las claves se guardan como hash. Lo usan los webhooks (por host de destino) y la
 * pasarela de IA (por host del proveedor, con GuardedHttpsClient).
 */
final class CircuitBreaker
{
    public const THRESHOLD = 5;
    public const COOLDOWN = 60;
    public const MAX_COOLDOWN = 3600;
    /** Segundos que se reserva la llamada de prueba antes de dejar probar a otra petición. */
    public const PROBE = 60;

    /** @param (Closure(): int)|null $clock */
    public function __construct(private readonly string $directory, private readonly ?Closure $clock = null)
    {
    }

    /** ¿Se puede llamar al destino? En semiabierto, solo la primera petición (la de prueba). */
    public function allow(string $key): bool
    {
        $allowed = false;
        $this->mutate($key, function (array $s) use (&$allowed): array {
            $now = $this->now();
            if ($s['open_until'] === 0) {
                $allowed = true;
            } elseif ($s['open_until'] <= $now && $s['probe_until'] <= $now) {
                $s['probe_until'] = $now + self::PROBE;
                $allowed = true;
            }
            return $s;
        });
        return $allowed;
    }

    public function success(string $key): void
    {
        if (is_file($this->path($key))) {
            @unlink($this->path($key));
        }
    }

    public function failure(string $key): void
    {
        $this->mutate($key, function (array $s): array {
            $now = $this->now();
            $s['failures']++;
            // Falla la llamada de prueba, o se llega al umbral: se abre (más tiempo cada vez).
            if ($s['open_until'] > 0 || $s['failures'] >= self::THRESHOLD) {
                $s['opens']++;
                $s['open_until'] = $now + min(self::MAX_COOLDOWN, self::COOLDOWN * 2 ** min(10, $s['opens'] - 1));
                $s['probe_until'] = 0;
            }
            return $s;
        });
    }

    /** Segundos hasta que se pueda volver a probar (0 si está cerrado o ya se puede probar). */
    public function retryIn(string $key): int
    {
        $s = $this->read($key);
        return max(0, $s['open_until'] - $this->now(), $s['open_until'] > 0 ? $s['probe_until'] - $this->now() : 0);
    }

    /** @return 'closed'|'open'|'half_open' */
    public function state(string $key): string
    {
        $s = $this->read($key);
        return $s['open_until'] === 0 ? 'closed' : ($s['open_until'] > $this->now() ? 'open' : 'half_open');
    }

    /** Borra los estados sin cambios desde hace más de un día (tarea diaria). */
    public function purgeStale(): int
    {
        $deleted = 0;
        foreach (glob($this->directory . '/*.json') ?: [] as $file) {
            if (@filemtime($file) < time() - 86400 && @unlink($file)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    /** @return array{failures: int, opens: int, open_until: int, probe_until: int} */
    private function read(string $key): array
    {
        $raw = @file_get_contents($this->path($key));
        return self::decode($raw === false ? '' : $raw);
    }

    /** @param callable(array{failures: int, opens: int, open_until: int, probe_until: int}): array{failures: int, opens: int, open_until: int, probe_until: int} $change */
    private function mutate(string $key, callable $change): void
    {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0770, true);
        }
        $handle = @fopen($this->path($key), 'c+');
        if ($handle === false) {
            // Sin almacenamiento no hay circuito: se deja pasar todo (como sin breaker).
            error_log('[KALYX] CircuitBreaker: no se puede escribir en ' . $this->directory);
            $change(self::decode(''));
            return;
        }
        try {
            flock($handle, LOCK_EX);
            $state = $change(self::decode((string) stream_get_contents($handle)));
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($state));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function path(string $key): string
    {
        return $this->directory . '/' . hash('sha256', $key) . '.json';
    }

    /** @return array{failures: int, opens: int, open_until: int, probe_until: int} */
    private static function decode(string $raw): array
    {
        $d = json_decode($raw, true);
        $d = is_array($d) ? $d : [];
        return [
            'failures' => (int) ($d['failures'] ?? 0),
            'opens' => (int) ($d['opens'] ?? 0),
            'open_until' => (int) ($d['open_until'] ?? 0),
            'probe_until' => (int) ($d['probe_until'] ?? 0),
        ];
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
