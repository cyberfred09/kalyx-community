<?php
declare(strict_types=1);

namespace Kalyx\Core\Support;

defined('KALYX_ENTRY') || exit;

/**
 * Trabajo que se hace después de entregar la respuesta (ADR-0047, D14): por ejemplo, enviar el
 * correo de recuperación, para que el tiempo del SMTP no delate qué cuentas existen.
 * Application::terminate() cierra la conexión y llama a run(). En la consola y en los tests, el
 * llamador ejecuta run() cuando quiere.
 */
final class AfterResponse
{
    /** @var list<\Closure(): void> */
    private array $tasks = [];

    public function __construct(private readonly ?Logger $logger = null)
    {
    }

    /** @param callable(): void $task */
    public function push(callable $task): void
    {
        $this->tasks[] = \Closure::fromCallable($task);
    }

    public function pending(): bool
    {
        return $this->tasks !== [];
    }

    /** Ejecuta las tareas pendientes; el fallo de una no impide las demás. */
    public function run(): void
    {
        while (($task = array_shift($this->tasks)) !== null) {
            try {
                $task();
            } catch (\Throwable $e) {
                $this->logger?->error('Tarea tras la respuesta', ['error' => $e::class . ': ' . $e->getMessage()]);
            }
        }
    }
}
