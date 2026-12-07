<?php
declare(strict_types=1);

namespace Kalyx\Core\Scheduler;

use Closure;
use Throwable;

defined('KALYX_ENTRY') || exit;

/**
 * Tareas periódicas sin cron (ADR-0034).
 *
 * - Cada tarea tiene un nombre, una etiqueta, una frecuencia en segundos y un callable que
 *   devuelve un resumen corto ("Borradas: 3").
 * - Se disparan al final de las peticiones web, después de enviar la respuesta
 *   (Application::terminate), como mucho una comprobación cada CHECK_EVERY segundos, o por
 *   cron con `php kalyx schedule:run`. Si el cron se ha visto hace menos de CRON_GRACE, el
 *   disparo por peticiones se desactiva solo.
 * - Nunca dos a la vez (flock no bloqueante) y con presupuesto de tiempo: no se empieza una
 *   tarea nueva si ya se ha consumido; las pendientes siguen en la siguiente comprobación.
 * - El estado (última ejecución, resultado, próxima) vive en un JSON en storage/cache: no
 *   necesita la base de datos para decidir si hay trabajo.
 */
final class Scheduler
{
    public const CHECK_EVERY = 900;
    public const WEB_BUDGET = 5.0;
    public const CRON_BUDGET = 240.0;
    public const CRON_GRACE = 7200;
    /** Una tarea que falla se reintenta como pronto en una hora (o en su frecuencia, si es menor). */
    private const RETRY_AFTER = 3600;

    /** @var array<string, array{label: string, every: int, run: Closure(): string}> */
    private array $tasks = [];

    /** @param (Closure(): int)|null $clock */
    public function __construct(
        private readonly string $stateFile,
        private readonly ?Closure $clock = null,
    ) {
    }

    /** @param callable(): string $run */
    public function add(string $name, string $label, int $every, callable $run): void
    {
        if (!preg_match('/^[a-z][a-z0-9_.-]{1,63}$/', $name) || $every < 60) {
            throw new \InvalidArgumentException("Tarea programada no válida: {$name}");
        }
        $this->tasks[$name] = ['label' => $label, 'every' => $every, 'run' => Closure::fromCallable($run)];
    }

    /** ¿Toca comprobar desde una petición web? Solo lee el estado (barato). */
    public function shouldTrigger(): bool
    {
        if ($this->tasks === []) {
            return false;
        }
        $state = $this->state();
        return !$this->cronActive($state) && $this->now() - (int) ($state['last_check'] ?? 0) >= self::CHECK_EVERY;
    }

    /** @param array<string, mixed>|null $state */
    public function cronActive(?array $state = null): bool
    {
        $state ??= $this->state();
        return $this->now() - (int) ($state['cron_seen'] ?? 0) < self::CRON_GRACE;
    }

    /**
     * Ejecuta las tareas que tocan dentro del presupuesto.
     *
     * @param bool $fromCron desde la consola: sin la espera de 15 minutos y con presupuesto largo
     * @param bool $markCron recordar que hay cron (desactiva el disparo por visitas); no en una ejecución a mano
     * @return array<string, array{status: string, message: string}>|null null si otra ejecución tiene el bloqueo
     */
    public function run(bool $fromCron = false, ?float $budget = null, bool $markCron = true): ?array
    {
        $budget ??= $fromCron ? self::CRON_BUDGET : self::WEB_BUDGET;
        $dir = dirname($this->stateFile);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            return null;
        }
        $lock = @fopen($this->stateFile . '.lock', 'c');
        if ($lock === false) {
            return null;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;
        }
        try {
            $state = $this->state();
            $now = $this->now();
            // Otra petición pudo comprobar mientras esperábamos: no repetir.
            if (!$fromCron && $now - (int) ($state['last_check'] ?? 0) < self::CHECK_EVERY) {
                return [];
            }
            $state['last_check'] = $now;
            if ($fromCron && $markCron) {
                $state['cron_seen'] = $now;
            }
            $this->write($state);

            $started = microtime(true);
            $results = [];
            foreach ($this->due($state) as $name) {
                if (microtime(true) - $started >= $budget) {
                    break;
                }
                $task = $this->tasks[$name];
                $t0 = microtime(true);
                try {
                    $message = mb_substr((string) ($task['run'])(), 0, 200);
                    $status = 'ok';
                    $next = $this->now() + $task['every'];
                } catch (Throwable $e) {
                    $message = mb_substr($e::class . ': ' . $e->getMessage(), 0, 200);
                    $status = 'error';
                    $next = $this->now() + min($task['every'], self::RETRY_AFTER);
                    error_log("[KALYX] Tarea programada {$name}: {$message}");
                }
                $state['tasks'][$name] = [
                    'last_run' => $this->now(),
                    'next_run' => $next,
                    'status' => $status,
                    'message' => $message,
                    'duration_ms' => (int) round((microtime(true) - $t0) * 1000),
                ];
                $this->write($state);
                $results[$name] = ['status' => $status, 'message' => $message];
            }
            return $results;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Estado de cada tarea para el panel.
     *
     * @return list<array{name: string, label: string, every: int, last_run: ?int, next_run: int, status: string, message: string}>
     */
    public function status(): array
    {
        $state = $this->state();
        $out = [];
        foreach ($this->tasks as $name => $task) {
            $s = is_array($state['tasks'][$name] ?? null) ? $state['tasks'][$name] : [];
            $out[] = [
                'name' => $name,
                'label' => $task['label'],
                'every' => $task['every'],
                'last_run' => isset($s['last_run']) ? (int) $s['last_run'] : null,
                'next_run' => (int) ($s['next_run'] ?? 0),
                'status' => (string) ($s['status'] ?? 'pending'),
                'message' => (string) ($s['message'] ?? ''),
            ];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        $raw = is_file($this->stateFile) ? @file_get_contents($this->stateFile) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) ? $data : [];
    }

    /**
     * Tareas vencidas, la más atrasada primero (las que nunca han corrido, antes).
     *
     * @param array<string, mixed> $state
     * @return list<string>
     */
    private function due(array $state): array
    {
        $now = $this->now();
        $due = [];
        foreach (array_keys($this->tasks) as $name) {
            $next = (int) ($state['tasks'][$name]['next_run'] ?? 0);
            if ($next <= $now) {
                $due[$name] = $next;
            }
        }
        asort($due);
        return array_keys($due);
    }

    /** @param array<string, mixed> $state */
    private function write(array $state): void
    {
        $tmp = $this->stateFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE)) !== false) {
            @chmod($tmp, 0660);
            @rename($tmp, $this->stateFile);
        }
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
