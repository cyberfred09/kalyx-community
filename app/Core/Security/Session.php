<?php
declare(strict_types=1);

namespace Kalyx\Core\Security;

defined('KALYX_ENTRY') || exit;

/**
 * Sesión endurecida y perezosa.
 *
 * - strict mode, solo cookies, HttpOnly, SameSite=Strict, Secure bajo HTTPS.
 * - Almacenamiento aislado en storage/sessions y caducidad por inactividad.
 * - Perezosa: no se crea sesión (ni cookie, ni archivo) para visitantes anónimos
 *   hasta que algo escribe en ella. Evita llenar el disco con peticiones masivas.
 *
 * Con $native = false funciona en memoria (tests y CLI).
 */
final class Session
{
    public const COOKIE_NAME = 'KALYXSID';
    private const IDLE_TIMEOUT = 7200;
    private const LAST_ACTIVITY = '_last_activity';

    /** @var array<string, mixed> */
    private array $memory = [];
    /** @var array{secure: bool, savePath: string, cookiePath: string, cookiePresent: bool}|null */
    private ?array $options = null;

    /**
     * Borra los archivos de sesión sin actividad desde hace $olderThan segundos (tarea diaria,
     * ADR-0034). Muchas distribuciones desactivan el recolector de PHP (gc_probability = 0).
     */
    public static function purgeFiles(string $dir, int $olderThan): int
    {
        $deleted = 0;
        foreach (glob(rtrim($dir, '/') . '/sess_*') ?: [] as $file) {
            if (is_file($file) && @filemtime($file) < time() - $olderThan && @unlink($file)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    public function __construct(private readonly bool $native = true)
    {
    }

    /**
     * Registra los parámetros de la sesión sin abrirla.
     * $cookiePresent: el cliente ya envió cookie de sesión (hay que reanudarla al leer).
     */
    public function configure(bool $secure, string $savePath, string $cookiePath, bool $cookiePresent): void
    {
        $this->options = compact('secure', 'savePath', 'cookiePath', 'cookiePresent');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->read()[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->read());
    }

    public function set(string $key, mixed $value): void
    {
        if ($this->open()) {
            $_SESSION[$key] = $value;
            return;
        }
        $this->memory[$key] = $value;
    }

    public function remove(string $key): void
    {
        $this->read();
        if ($this->native && session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION[$key]);
            return;
        }
        unset($this->memory[$key]);
    }

    /** Nuevo identificador de sesión (obligatorio tras login / cambio de privilegios). */
    public function regenerate(): void
    {
        if ($this->open()) {
            session_regenerate_id(true);
        }
    }

    public function destroy(): void
    {
        if ($this->native && session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            $params = session_get_cookie_params();
            setcookie(self::COOKIE_NAME, '', [
                'expires' => time() - 3600,
                'path' => $params['path'],
                'secure' => $params['secure'],
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
            session_destroy();
        }
        $this->memory = [];
        if ($this->options !== null) {
            $this->options['cookiePresent'] = false;
        }
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        if ($this->native && ($this->options['cookiePresent'] ?? false)) {
            $this->open();
        }
        if ($this->native && session_status() === PHP_SESSION_ACTIVE) {
            return $_SESSION;
        }
        return $this->memory;
    }

    /** Abre la sesión nativa si procede. Devuelve true si $_SESSION está activo. */
    private function open(): bool
    {
        if (!$this->native || $this->options === null || PHP_SAPI === 'cli') {
            return false;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            return true;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.gc_maxlifetime', (string) self::IDLE_TIMEOUT);
        if (is_dir($this->options['savePath']) && is_writable($this->options['savePath'])) {
            session_save_path($this->options['savePath']);
        }
        session_name(self::COOKIE_NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $this->options['cookiePath'],
            'secure' => $this->options['secure'],
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        if (!session_start()) {
            return false;
        }

        // Datos escritos antes de abrir la sesión (p. ej. token CSRF) no se pierden.
        foreach ($this->memory as $key => $value) {
            $_SESSION[$key] = $value;
        }
        $this->memory = [];

        $last = $_SESSION[self::LAST_ACTIVITY] ?? null;
        if (is_int($last) && time() - $last > self::IDLE_TIMEOUT) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION[self::LAST_ACTIVITY] = time();
        return true;
    }
}
