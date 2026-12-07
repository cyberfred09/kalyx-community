<?php
declare(strict_types=1);

namespace Kalyx\Installer;

use Kalyx\Core\Application;
use Kalyx\Core\Database\Connection;
use Kalyx\Core\Database\DatabaseException;
use Kalyx\Core\Database\MigrationRunner;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Auth;
use Kalyx\Core\Security\Crypto;
use Kalyx\Domain\DatabaseSeeder;
use Throwable;

use Kalyx\Core\I18n\Translator;

defined('KALYX_ENTRY') || exit;

/**
 * Lógica de instalación, independiente de la interfaz web
 * (reutilizable por un futuro instalador CLI).
 */
final class Installer
{
    public const KEY_FILE = 'storage/install.key';
    public const LOCK_FILE = 'storage/installed.lock';

    /** Versiones mínimas (ADR-0038): CHECK aplicado, JSON_TABLE y valores por defecto con expresión. */
    public const MIN_VERSIONS = ['PostgreSQL' => '14', 'MySQL' => '8.0.16', 'MariaDB' => '10.6'];

    private readonly Translator $tr;

    /** @param Translator|null $translator idioma del Wizard (ADR-0042); por defecto, español */
    public function __construct(private readonly string $root, ?Translator $translator = null)
    {
        $this->tr = $translator ?? new Translator($root);
    }

    /** @param array<string, scalar> $params */
    private function t(string $text, array $params = []): string
    {
        return $this->tr->t($text, $params);
    }

    // ------------------------------------------------------------------
    // Clave de instalación: prueba de que quien instala tiene acceso al servidor.
    // ------------------------------------------------------------------

    public function keyPath(): string
    {
        return $this->root . '/' . self::KEY_FILE;
    }

    public function ensureInstallKey(): void
    {
        if (is_file($this->keyPath())) {
            return;
        }
        $key = implode('-', str_split(Crypto::randomToken(12), 6));
        $tmp = $this->keyPath() . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $key . "\n", LOCK_EX) === false) {
            throw new InstallerException($this->t('No se pudo crear la clave de instalación en storage/.'));
        }
        @chmod($tmp, 0640);
        // link() falla si otro proceso la creó a la vez: gana la primera.
        if (!@link($tmp, $this->keyPath()) && !is_file($this->keyPath())) {
            @rename($tmp, $this->keyPath());
        }
        @unlink($tmp);
    }

    public function verifyInstallKey(string $candidate): bool
    {
        $stored = @file_get_contents($this->keyPath());
        if (!is_string($stored)) {
            return false;
        }
        $normalize = static fn (string $v): string => strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $v));
        $expected = $normalize($stored);
        return $expected !== '' && hash_equals($expected, $normalize($candidate));
    }

    // ------------------------------------------------------------------
    // Base de datos
    // ------------------------------------------------------------------

    /**
     * Prueba la conexión y valida que la base de datos es apta.
     *
     * @param array<string, mixed> $config
     * @return array{errors: list<string>, warnings: list<string>, info: list<string>}
     */
    public function inspectDatabase(array $config): array
    {
        $report = ['errors' => [], 'warnings' => [], 'info' => []];
        $db = new Connection($config);

        try {
            $server = $db->server();
        } catch (DatabaseException $e) {
            $detail = $e->getPrevious()?->getMessage() ?? $e->getMessage();
            $report['errors'][] = $this->t('No se pudo conectar: {detalle}', ['detalle' => self::cleanPdoMessage($detail)]);
            return $report;
        } catch (\PDOException $e) {
            $report['errors'][] = $this->t('No se pudo conectar: {detalle}', ['detalle' => self::cleanPdoMessage($e->getMessage())]);
            return $report;
        }

        $report['info'][] = $server['engine'] . ' ' . $server['version'];
        $minimum = self::MIN_VERSIONS[$server['engine']];
        if (version_compare($server['version'], $minimum, '<')) {
            $report['errors'][] = $this->t('Se requiere {motor} {version} o superior.', ['motor' => $server['engine'], 'version' => $minimum]);
            return $report;
        }

        if ($db->driver()->name() === 'pgsql') {
            $this->inspectPostgres($db, $report);
        } else {
            $this->inspectMysql($db, $report);
        }

        if ($db->tableExists('users') && (int) $db->scalar('SELECT COUNT(*) FROM users') > 0) {
            $report['errors'][] = $this->t('Esta base de datos ya contiene una instalación de KALYX con usuarios. Usa una base de datos vacía.');
        }

        return $report;
    }

    /** @param array{errors: list<string>, warnings: list<string>, info: list<string>} $report */
    private function inspectPostgres(Connection $db, array &$report): void
    {
        if ($db->scalar("SELECT has_schema_privilege(current_user, 'public', 'CREATE')") !== true) {
            $report['errors'][] = $this->t('El usuario no puede crear tablas en el esquema public (GRANT CREATE ON SCHEMA public).');
        }
        if ($db->scalar('SELECT rolsuper FROM pg_roles WHERE rolname = current_user') === true) {
            $report['warnings'][] = $this->t('El usuario es SUPERUSER. Recomendado: un rol dedicado sin privilegios de administración.');
        }
        if ($db->scalar("SELECT 1 FROM pg_extension WHERE extname = 'vector'") !== null) {
            $report['info'][] = $this->t('Extensión pgvector instalada (lista para la v3).');
        } elseif ($db->scalar("SELECT 1 FROM pg_available_extensions WHERE name = 'vector'") !== null) {
            $report['warnings'][] = $this->t('pgvector está disponible pero no instalada: un superusuario debe ejecutar CREATE EXTENSION vector antes de la v3.');
        } else {
            $report['warnings'][] = $this->t('pgvector no está disponible en este servidor: será necesaria para los módulos de IA (v3).');
        }
    }

    /**
     * MySQL/MariaDB (ADR-0038): se prueba de verdad crear una tabla y un trigger en una tabla
     * temporal de nombre único, que se borra al terminar.
     *
     * @param array{errors: list<string>, warnings: list<string>, info: list<string>} $report
     */
    private function inspectMysql(Connection $db, array &$report): void
    {
        $probe = 'kalyx_probe_' . bin2hex(random_bytes(4));
        try {
            $db->exec("CREATE TABLE {$probe} (id INT PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
        } catch (\PDOException $e) {
            $report['errors'][] = $this->t('El usuario no puede crear tablas en esta base de datos: {detalle}', ['detalle' => self::cleanPdoMessage($e->getMessage())]);
            return;
        }
        try {
            try {
                $db->exec("CREATE TRIGGER {$probe}_t BEFORE DELETE ON {$probe} FOR EACH ROW SET @kalyx_probe = 1");
                $report['info'][] = $this->t('Triggers disponibles: el registro de auditoría será inalterable también en la base de datos.');
            } catch (\PDOException) {
                $report['warnings'][] = $this->t('El servidor no permite crear triggers a este usuario (habitual en MySQL con binlog). KALYX funciona igual y la cadena de hashes detecta cualquier cambio en la auditoría, pero sin la protección extra de la base de datos.');
            }
        } finally {
            $db->exec("DROP TABLE IF EXISTS {$probe}");
        }
        $grants = implode("\n", array_map(static fn (array $r): string => (string) reset($r), $db->select('SHOW GRANTS FOR CURRENT_USER()')));
        if (preg_match('/GRANT (ALL PRIVILEGES|.*\bSUPER\b).* ON \*\.\*/i', $grants)) {
            $report['warnings'][] = $this->t('El usuario tiene privilegios globales sobre todo el servidor. Recomendado: un usuario con permisos solo sobre esta base de datos.');
        }
    }

    // ------------------------------------------------------------------
    // Instalación
    // ------------------------------------------------------------------

    /**
     * Ejecuta la instalación completa.
     *
     * Orden: configuración → migraciones → datos iniciales + admin (una transacción) → bloqueo.
     * Si algo falla antes del bloqueo, el Wizard puede repetirse sin efectos residuales:
     * las migraciones aplicadas se saltan, los datos iniciales son idempotentes y la
     * configuración se sobrescribe.
     *
     * @param array<string, mixed> $database
     * @param array{name: string, url: string, timezone: string} $site
     * @param array{email: string, first_name: string, last_name: string, password: string} $admin
     * @return array{id: int, stamp: string} id del administrador y huella de sus credenciales (para iniciar su sesión)
     */
    public function install(array $database, array $site, array $admin, string $ip, string $userAgent): array
    {
        if (is_file($this->root . '/' . self::LOCK_FILE)) {
            throw new InstallerException($this->t('KALYX ya está instalado.'));
        }

        $this->writeConfig('database', $database);
        $this->writeConfig('app', [
            'name' => $site['name'],
            'url' => rtrim($site['url'], '/'),
            'debug' => false,
            'timezone' => $site['timezone'],
            // Idioma del sitio: el elegido en el Wizard (ADR-0042).
            'locale' => $this->tr->locale(),
            'key' => Crypto::generateKey(),
        ]);

        $passwordHash = Auth::hashPassword($admin['password']);
        $db = new Connection($database);
        try {
            $applied = (new MigrationRunner($db, $this->root . '/database/migrations'))->migrate(Application::SCHEMA_VERSION);

            $adminId = $db->transaction(function (Connection $db) use ($admin, $site, $passwordHash, $ip, $userAgent, $applied): int {
                if ((int) $db->scalar('SELECT COUNT(*) FROM users') > 0) {
                    throw new InstallerException($this->t('La base de datos ya contiene usuarios: no se sobrescribe una instalación existente.'));
                }
                DatabaseSeeder::run($db, $site['name']);
                $roleId = (int) $db->scalar("SELECT id FROM roles WHERE slug = 'full-access'");

                $id = (int) $db->insert('users', [
                    'role_id' => $roleId,
                    'email' => $admin['email'],
                    'password_hash' => $passwordHash,
                    'first_name' => $admin['first_name'],
                    'last_name' => $admin['last_name'],
                    'is_active' => true,
                ]);

                (new AuditTrail($db))->record($id, 'system.installed', 'system', 'kalyx', [
                    'version' => Application::VERSION,
                    'schema' => Application::SCHEMA_VERSION,
                    'migrations' => $applied,
                    'admin_email' => $admin['email'],
                ], $ip, $userAgent);

                return $id;
            });
        } catch (InstallerException $e) {
            throw $e;
        } catch (DatabaseException $e) {
            throw new InstallerException(self::cleanPdoMessage($e->getMessage()), 0, $e);
        } catch (Throwable $e) {
            throw new InstallerException($this->t('Error inesperado durante la instalación: {detalle}', ['detalle' => $e->getMessage()]), 0, $e);
        }

        $this->lock($adminId);
        return ['id' => $adminId, 'stamp' => Auth::credentialStamp($passwordHash)];
    }

    /**
     * Instalación desde una copia (ADR-0050, B8): en lugar de crear un administrador, restaura una
     * copia .kxb (cuentas incluidas) y bloquea el instalador. Es el camino para mover un sitio.
     *
     * @param array<string, mixed> $database
     * @return array{site_url: string, site_name: string, audit_ok: bool}
     */
    public function restore(array $database, string $backupPath, string $passphrase, string $timezone, string $ip, string $userAgent): array
    {
        if (is_file($this->root . '/' . self::LOCK_FILE)) {
            throw new InstallerException($this->t('KALYX ya está instalado.'));
        }
        $db = new Connection($database);
        $restorer = new \Kalyx\Domain\Backup\BackupRestorer($this->root, $db);
        try {
            if ($db->tableExists('users') && (int) $db->scalar('SELECT COUNT(*) FROM users') > 0) {
                throw new InstallerException($this->t('La base de datos ya contiene usuarios: no se sobrescribe una instalación existente.'));
            }
            $info = $restorer->inspect($backupPath, $passphrase);
            $manifest = $info['manifest'];
            $key = $info['key'] ?? Crypto::generateKey();
            $this->writeConfig('database', $database);
            $this->writeConfig('app', [
                'name' => (string) ($manifest['site_name'] ?? 'KALYX'),
                'url' => rtrim((string) ($manifest['site_url'] ?? ''), '/'),
                'debug' => false,
                'timezone' => $timezone,
                'locale' => $this->tr->locale(),
                'key' => $key,
            ]);
            $result = $restorer->restore($backupPath, $passphrase, $key, true, 'wizard', 'wizard', $ip, $userAgent);
            $adminId = (int) $db->scalar("SELECT MIN(u.id) FROM users u JOIN role_permissions rp ON rp.role_id = u.role_id JOIN permissions p ON p.id = rp.permission_id WHERE p.name = '*' AND u.is_active = TRUE");
        } catch (InstallerException $e) {
            throw $e;
        } catch (\Kalyx\Domain\Backup\BackupException $e) {
            throw new InstallerException($e->getMessage(), 0, $e);
        } catch (DatabaseException $e) {
            throw new InstallerException(self::cleanPdoMessage($e->getMessage()), 0, $e);
        } catch (Throwable $e) {
            throw new InstallerException($this->t('Error inesperado durante la instalación: {detalle}', ['detalle' => $e->getMessage()]), 0, $e);
        }
        $this->lock($adminId);
        return ['site_url' => (string) ($manifest['site_url'] ?? ''), 'site_name' => (string) ($manifest['site_name'] ?? ''), 'audit_ok' => $result['audit_ok']];
    }

    private function lock(int $adminId): void
    {
        $lock = json_encode([
            'installed_at' => date(DATE_ATOM),
            'version' => Application::VERSION,
            'schema' => Application::SCHEMA_VERSION,
            'admin_id' => $adminId,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        if (@file_put_contents($this->root . '/' . self::LOCK_FILE, $lock . "\n", LOCK_EX) === false) {
            throw new InstallerException($this->t('Instalación completada, pero no se pudo crear storage/installed.lock. Créalo manualmente para bloquear el instalador.'));
        }
        @chmod($this->root . '/' . self::LOCK_FILE, 0640);
        @unlink($this->keyPath());
    }

    /**
     * Escribe config/<name>.php de forma atómica con permisos 0600.
     *
     * @param array<string, mixed> $data
     */
    private function writeConfig(string $name, array $data): void
    {
        $path = $this->root . '/config/' . $name . '.php';
        $content = "<?php\n/**\n * KALYX CMS - Generado por el Wizard de instalación el " . date('Y-m-d H:i:s') . ".\n"
            . " * No subir al repositorio: contiene secretos.\n */\n"
            . "defined('KALYX_ENTRY') || exit;\n\nreturn " . var_export($data, true) . ";\n";

        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $old = umask(0077);
        try {
            if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
                throw new InstallerException($this->t('No se pudo escribir config/{nombre}.php: revisa los permisos de config/.', ['nombre' => $name]));
            }
        } finally {
            umask($old);
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new InstallerException($this->t('No se pudo crear config/{nombre}.php.', ['nombre' => $name]));
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }

    /** Recorta el prefijo SQLSTATE y el DSN de los mensajes de PDO. */
    private static function cleanPdoMessage(string $message): string
    {
        $message = (string) preg_replace('/^SQLSTATE\[[^\]]+\]\s*(\[\d+\]\s*)?/', '', $message);
        return trim((string) preg_replace('/\s+/', ' ', $message));
    }
}
