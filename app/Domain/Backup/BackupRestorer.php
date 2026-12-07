<?php
declare(strict_types=1);

namespace Kalyx\Domain\Backup;

use Kalyx\Core\Application;
use Kalyx\Core\Database\Connection;
use Kalyx\Core\Database\MigrationRunner;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Crypto;
use Kalyx\Core\Security\Session;
use Kalyx\Domain\DatabaseSeeder;
use Kalyx\Domain\Media\MediaStorage;

defined('KALYX_ENTRY') || exit;

/**
 * Restaurar una copia (ADR-0050, B6–B9). No depende del contenedor: lo usan el panel, la consola
 * y el Wizard (instalación nueva).
 *
 * 1. inspect(): lee la copia entera y comprueba cifrado, nombres, índice y versión, sin tocar nada.
 * 2. restore(), en mantenimiento (storage/restoring.lock):
 *    - borra las tablas de KALYX (solo las suyas) y crea el esquema hasta la versión de la copia;
 *    - carga las filas (columnas en lista blanca, consultas parametrizadas, fechas al formato del
 *      motor) y reajusta las secuencias;
 *    - aplica las migraciones que falten y los datos iniciales (idempotentes);
 *    - medios: se comprueban y escriben en una carpeta temporal y se cambian al final;
 *    - clave de la aplicación (B7), sesiones cerradas, cadena de auditoría comprobada y
 *      system.backup_restored al final.
 */
final class BackupRestorer
{
    public const LOCK = 'storage/restoring.lock';

    public function __construct(
        private readonly string $root,
        private readonly Connection $db,
    ) {
    }

    /**
     * Comprueba la copia sin tocar nada.
     *
     * @return array{manifest: array<string, mixed>, has_key: bool, key: string|null}
     * @throws BackupException
     */
    public function inspect(string $path, string $passphrase): array
    {
        @set_time_limit(0);
        $key = null;
        $manifest = BackupFile::read($path, $passphrase, static function (string $name, int $size, \Generator $chunks) use (&$key): void {
            if ($name === 'app-key' && $size <= 200) {
                $key = implode('', iterator_to_array($chunks, false));
            } elseif (str_starts_with($name, 'files/')) {
                // Los medios se comprueban aquí, antes de tocar nada (B9).
                $head = '';
                foreach ($chunks as $piece) {
                    $head .= $piece;
                    if (strlen($head) >= 16) {
                        break;
                    }
                }
                if (!self::mediaLooksRight($name, $head)) {
                    throw new BackupException(t('La copia trae un archivo de medios que no es lo que dice ser ({archivo}).', ['archivo' => basename($name)]));
                }
            }
        });
        if (($manifest['format'] ?? null) !== 1 || !is_array($manifest['tables'] ?? null)) {
            throw new BackupException(t('La copia está incompleta o dañada.'));
        }
        $schema = (string) ($manifest['schema_version'] ?? '');
        $available = (new MigrationRunner($this->db, $this->root . '/database/migrations'))->available();
        if (!isset($available[$schema])) {
            throw new BackupException(t('La copia es de una versión de KALYX más nueva ({version}) o desconocida: actualiza KALYX antes de restaurarla.', ['version' => (string) ($manifest['kalyx_version'] ?? '?')]));
        }
        if (strcmp($schema, Application::SCHEMA_VERSION) > 0) {
            throw new BackupException(t('La copia es de una versión de KALYX más nueva ({version}) o desconocida: actualiza KALYX antes de restaurarla.', ['version' => (string) ($manifest['kalyx_version'] ?? '?')]));
        }
        if ($key !== null) {
            try {
                Crypto::fromBase64($key);
            } catch (\Throwable) {
                throw new BackupException(t('La copia está incompleta o dañada.'));
            }
        }
        return ['manifest' => $manifest, 'has_key' => $key !== null, 'key' => $key];
    }

    /**
     * Restaura. $currentKey es la clave de la aplicación actual; si $useBackupKey y la copia trae
     * la suya, se devuelve en 'app_key' para que quien llama la escriba en config/app.php.
     *
     * @return array{app_key: string|null, unreadable: list<string>, mfa_reset: int, audit_ok: bool, tables: int, files: int}
     * @throws BackupException
     */
    public function restore(string $path, string $passphrase, string $currentKey, bool $useBackupKey, string $by, string $origin, string $ip, string $ua): array
    {
        @set_time_limit(0);
        ignore_user_abort(true);
        $inspected = $this->inspect($path, $passphrase);
        $manifest = $inspected['manifest'];
        $lock = $this->root . '/' . self::LOCK;
        file_put_contents($lock, (string) time(), LOCK_EX);
        $tmpMedia = $this->root . '/storage/backups/.restore-' . bin2hex(random_bytes(6));
        try {
            $runner = new MigrationRunner($this->db, $this->root . '/database/migrations');
            $this->dropKalyxTables();
            $runner->migrate((string) $manifest['schema_version']);
            [$tables, $files] = $this->load($path, $passphrase, $manifest, $tmpMedia);
            $this->resetSequences();
            $runner->migrate(Application::SCHEMA_VERSION);
            DatabaseSeeder::run($this->db, (string) ($manifest['site_name'] ?? 'Mi sitio'));
            $leftover = !empty($manifest['media']) ? $this->swapMedia($tmpMedia) : 0;
            // Copias anteriores a la v2 no traen comprobantes: entonces no se tocan los que hay.
            $leftover += !empty($manifest['receipts']) ? $this->swapReceipts($tmpMedia . '/receipts') : 0;
            $leftover += !empty($manifest['downloads']) ? $this->swapReceipts($tmpMedia . '/downloads', 'downloads') : 0;
            $leftover += !empty($manifest['knowledge']) ? $this->swapReceipts($tmpMedia . '/knowledge', 'knowledge') : 0;
            $key = $useBackupKey && $inspected['key'] !== null ? $inspected['key'] : $currentKey;
            [$unreadable, $mfaReset] = $this->checkSecrets($key, $ip, $ua);
            Session::purgeFiles($this->root . '/storage/sessions', -1);
            @unlink($this->root . '/storage/cache/schema.version');
            $audit = new AuditTrail($this->db);
            $auditOk = $audit->verify() === null;
            $audit->record(null, 'system.backup_restored', 'backup', basename($path), [
                'by' => $by, 'origin' => $origin, 'created_at' => $manifest['created_at'] ?? null, 'kalyx_version' => $manifest['kalyx_version'] ?? null,
                'engine' => $manifest['engine'] ?? null, 'media' => !empty($manifest['media']), 'app_key' => $key !== $currentKey ? 'backup' : 'server',
                'audit_chain' => $auditOk ? 'ok' : 'broken', 'media_leftover' => $leftover,
            ], $ip, $ua);
            return ['app_key' => $key !== $currentKey ? $key : null, 'unreadable' => $unreadable, 'mfa_reset' => $mfaReset, 'audit_ok' => $auditOk, 'tables' => $tables, 'files' => $files];
        } finally {
            BackupService::removeDir($tmpMedia);
            @unlink($lock);
        }
    }

    /** Borra las tablas de KALYX (y su registro de migraciones) para crear el esquema de la copia. */
    private function dropKalyxTables(): void
    {
        // Todas las de KALYX, también kalyx_locks: la migración 0001 de MySQL la vuelve a crear.
        $tables = KalyxSchema::tables($this->root, $this->db);
        if ($this->db->tableExists('schema_migrations')) {
            $tables[] = 'schema_migrations';
        }
        if ($tables === []) {
            return;
        }
        $d = $this->db->driver();
        $list = implode(', ', array_map($d->quoteIdentifier(...), $tables));
        if ($d->name() === 'pgsql') {
            $this->db->exec('DROP TABLE IF EXISTS ' . $list . ' CASCADE');
        } else {
            $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
            try {
                $this->db->exec('DROP TABLE IF EXISTS ' . $list);
            } finally {
                $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
        }
    }

    /**
     * Carga las filas y escribe los medios en la carpeta temporal.
     *
     * @param array<string, mixed> $manifest
     * @return array{0: int, 1: int} tablas y archivos
     */
    private function load(string $path, string $passphrase, array $manifest, string $tmpMedia): array
    {
        $known = array_flip(KalyxSchema::tables($this->root, $this->db));
        $mysql = $this->db->driver()->name() !== 'pgsql';
        $tables = 0;
        $files = 0;
        if ($mysql) {
            $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        }
        try {
            BackupFile::read($path, $passphrase, function (string $name, int $size, \Generator $chunks) use ($known, $tmpMedia, &$tables, &$files): void {
                if (str_starts_with($name, 'data/')) {
                    $table = substr($name, 5, -6);
                    if (!isset($known[$table])) {
                        throw new BackupException(t('La copia trae una tabla que esta versión no conoce ({tabla}).', ['tabla' => $table]));
                    }
                    $this->loadTable($table, $chunks);
                    $tables++;
                } elseif (str_starts_with($name, 'files/')) {
                    $this->writeMedia($tmpMedia . '/' . substr($name, 6), $chunks);
                    $files++;
                }
            });
        } finally {
            if ($mysql) {
                $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
        }
        return [$tables, $files];
    }

    /** @param \Generator<string> $chunks */
    private function loadTable(string $table, \Generator $chunks): void
    {
        $columns = KalyxSchema::columns($this->db, $table);
        $d = $this->db->driver();
        $statements = [];
        $this->db->transaction(function () use ($chunks, $columns, $table, $d, &$statements): void {
            $buffer = '';
            $insert = function (string $line) use ($columns, $table, $d, &$statements): void {
                $row = json_decode($line, true, 64, JSON_BIGINT_AS_STRING);
                if (!is_array($row) || $row === []) {
                    throw new BackupException(t('La copia está incompleta o dañada.'));
                }
                foreach (array_keys($row) as $col) {
                    if (!isset($columns[$col])) {
                        throw new BackupException(t('La copia trae una columna que no existe ({columna}).', ['columna' => $table . '.' . $col]));
                    }
                    if ($columns[$col] === 'generated') {
                        unset($row[$col]); // se calcula sola
                    }
                }
                $names = array_keys($row);
                $key = implode(',', $names);
                if (!isset($statements[$key])) {
                    $statements[$key] = $this->db->pdo()->prepare('INSERT INTO ' . $d->quoteIdentifier($table) . ' (' . implode(', ', array_map($d->quoteIdentifier(...), $names))
                        . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')');
                }
                $i = 1;
                foreach ($row as $col => $value) {
                    if ($value !== null && $columns[$col] === 'ts') {
                        $value = $this->db->timestamp(new \DateTimeImmutable((string) $value));
                    } elseif (is_array($value)) {
                        $value = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }
                    $statements[$key]->bindValue($i++, $value, match (true) {
                        $value === null => \PDO::PARAM_NULL,
                        is_bool($value) => \PDO::PARAM_BOOL,
                        is_int($value) => \PDO::PARAM_INT,
                        default => \PDO::PARAM_STR,
                    });
                }
                $statements[$key]->execute();
            };
            foreach ($chunks as $piece) {
                $buffer .= $piece;
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $insert(substr($buffer, 0, $pos));
                    $buffer = (string) substr($buffer, $pos + 1);
                }
            }
            if (trim($buffer) !== '') {
                $insert($buffer);
            }
        });
    }

    /** Reajusta las secuencias de PostgreSQL al mayor id cargado (MySQL lo hace solo). */
    private function resetSequences(): void
    {
        if ($this->db->driver()->name() !== 'pgsql') {
            return;
        }
        $rows = $this->db->select("SELECT table_name AS t, column_name AS c FROM information_schema.columns
                                    WHERE table_schema = current_schema() AND (column_default LIKE 'nextval(%' OR is_identity = 'YES')");
        foreach ($rows as $row) {
            $t = (string) $row['t'];
            $c = (string) $row['c'];
            $q = $this->db->driver()->quoteIdentifier(...);
            $this->db->scalar("SELECT setval(pg_get_serial_sequence(?, ?), COALESCE((SELECT MAX({$q($c)}) FROM {$q($t)}), 1), (SELECT MAX({$q($c)}) FROM {$q($t)}) IS NOT NULL)", [$t, $c]);
        }
    }

    /**
     * Escribe un medio en la carpeta temporal comprobando que su contenido es del tipo que dice su
     * extensión (mismas reglas que una subida, B9): una copia manipulada no puede dejar código.
     *
     * @param \Generator<string> $chunks
     */
    private function writeMedia(string $target, \Generator $chunks): void
    {
        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new BackupException(t('No se puede escribir la copia en el servidor.'));
        }
        $out = fopen($target, 'wb');
        $head = '';
        foreach ($chunks as $piece) {
            if (strlen($head) < 16) {
                $head .= substr($piece, 0, 16 - strlen($head));
            }
            fwrite($out, $piece);
        }
        fclose($out);
        if (!self::mediaLooksRight($target, $head)) {
            throw new BackupException(t('La copia trae un archivo de medios que no es lo que dice ser ({archivo}).', ['archivo' => basename($target)]));
        }
    }

    /**
     * ¿Empieza el archivo como corresponde a su extensión? (firma de WebP, GIF, MP4 o WebM). Los
     * comprobantes no tienen extensión: JPEG, PNG, WebP o PDF, lo único que admite su subida (C11).
     */
    private static function mediaLooksRight(string $name, string $head): bool
    {
        if (preg_match('#(?:^|/)receipts/[0-9a-f-]{36}$#', $name)) {
            return str_starts_with($head, "\xFF\xD8\xFF") || str_starts_with($head, "\x89PNG\r\n\x1A\n")
                || (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') || str_starts_with($head, '%PDF-');
        }
        // Productos digitales (v2.1): los mismos tipos que admite su subida (ZIP/EPUB, PDF, MP3, MP4, JPEG, PNG).
        if (preg_match('#(?:^|/)downloads/[0-9a-f-]{36}$#', $name)) {
            return str_starts_with($head, "PK\x03\x04") || str_starts_with($head, '%PDF-') || str_starts_with($head, 'ID3')
                || (strlen($head) > 1 && ord($head[0]) === 0xFF && in_array(ord($head[1]) & 0xFE, [0xFA, 0xF2, 0xE2], true))
                || substr($head, 4, 4) === 'ftyp' || str_starts_with($head, "\xFF\xD8\xFF") || str_starts_with($head, "\x89PNG\r\n\x1A\n");
        }
        // Originales de la base de conocimiento (V3-b2): PDF, DOCX (ZIP) o texto (Markdown, HTML, CSV).
        if (preg_match('#(?:^|/)knowledge/[0-9a-f-]{36}$#', $name)) {
            return str_starts_with($head, '%PDF-') || str_starts_with($head, "PK\x03\x04")
                || ($head !== '' && preg_match('/[\x00-\x08\x0E-\x1A\x1C-\x1F]/', $head) !== 1);
        }
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'webp' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP',
            'gif' => str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a'),
            'mp4' => substr($head, 4, 4) === 'ftyp',
            'webm' => str_starts_with($head, "\x1A\x45\xDF\xA3"),
            // Documentos (V3-b2): la comprobación completa se hizo al subirlos.
            'pdf' => str_starts_with($head, '%PDF-'),
            'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp' => str_starts_with($head, "PK\x03\x04"),
            'csv', 'txt' => preg_match('/[\x00-\x08\x0E-\x1A\x1C-\x1F]/', $head) !== 1,
            default => false,
        };
    }

    /**
     * Pone los medios de la copia (B6). Solo se escribe dentro de public/media y storage/media
     * (en un hosting el servidor web no puede escribir en public/ ni en storage/), sin mover
     * carpetas: primero los archivos de la copia y después se borran los que no estaban en ella.
     * Los que no se pueden borrar (p. ej. subidos por FTP con otro usuario) se cuentan.
     *
     * @return int archivos sobrantes que no se han podido borrar
     */
    private function swapMedia(string $tmpMedia): int
    {
        $leftover = 0;
        foreach (['public' => $this->root . '/public/media', 'private' => $this->root . '/storage/media'] as $kind => $live) {
            $label = $kind === 'public' ? 'public/media' : 'storage/media';
            $fail = static fn (): BackupException => new BackupException(t('No se pueden cambiar los medios: revisa los permisos de {carpeta}.', ['carpeta' => $label]));
            $wanted = [];
            $src = $tmpMedia . '/' . $kind;
            foreach (is_dir($src) ? self::files($src) : [] as $relative) {
                $target = $live . '/' . $relative;
                if ((!is_dir(dirname($target)) && !@mkdir(dirname($target), 0775, true)) || !(@rename($src . '/' . $relative, $target) || @copy($src . '/' . $relative, $target))) {
                    throw $fail();
                }
                $wanted[$relative] = true;
            }
            foreach (is_dir($live) ? self::files($live) : [] as $relative) {
                if (!isset($wanted[$relative]) && !@unlink($live . '/' . $relative)) {
                    $leftover++;
                }
            }
        }
        return $leftover;
    }

    /**
     * Pone los comprobantes (o los archivos digitales, 'downloads', o los originales privados de la
     * base de conocimiento, 'knowledge') de la copia en
     * storage/app/{$kind} (0700), como swapMedia: primero los de la copia y después se borran los
     * que no estaban en ella. Solo nombres UUID: la carpeta .parts de las subidas a medias no se toca.
     *
     * @return int sobrantes que no se han podido borrar
     */
    private function swapReceipts(string $src, string $kind = 'receipts'): int
    {
        $live = $this->root . '/storage/app/' . $kind;
        if (!is_dir($live) && !@mkdir($live, 0700, true) && !is_dir($live)) {
            throw new BackupException(t('No se pueden reponer los archivos de la copia: revisa los permisos de {carpeta}.', ['carpeta' => 'storage/app/' . $kind]));
        }
        $wanted = [];
        $uuid = '#^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$#D';
        foreach (is_dir($src) ? self::files($src, $uuid) : [] as $name) {
            if (!(@rename($src . '/' . $name, $live . '/' . $name) || @copy($src . '/' . $name, $live . '/' . $name))) {
                throw new BackupException(t('No se pueden reponer los archivos de la copia: revisa los permisos de {carpeta}.', ['carpeta' => 'storage/app/' . $kind]));
            }
            @chmod($live . '/' . $name, 0600);
            $wanted[$name] = true;
        }
        $leftover = 0;
        foreach (self::files($live, $uuid) as $name) {
            if (!isset($wanted[$name]) && !@unlink($live . '/' . $name)) {
                $leftover++;
            }
        }
        return $leftover;
    }

    /** @return list<string> archivos de medios (rutas relativas válidas) bajo $dir */
    private static function files(string $dir, string $pattern = '#^\d{4}/\d{2}/[a-f0-9]{20}(?:-\d{1,4})?\.(?:' . MediaStorage::EXTENSIONS . ')$#D'): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            /** @var \SplFileInfo $f */
            $relative = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
            if ($f->isFile() && !$f->isLink() && preg_match($pattern, $relative)) {
                $out[] = $relative;
            }
        }
        return $out;
    }

    /**
     * Con la clave que quedará en uso, ¿qué claves guardadas ya no se pueden leer? (B7) El 2FA de
     * las cuentas afectadas se desactiva (auditado) para que nadie se quede fuera.
     *
     * @return array{0: list<string>, 1: int}
     */
    private function checkSecrets(string $key, string $ip, string $ua): array
    {
        try {
            $crypto = Crypto::fromBase64($key);
        } catch (\Throwable) {
            return [[], 0];
        }
        $readable = static function (string $value) use ($crypto): bool {
            try {
                $crypto->decrypt($value);
                return true;
            } catch (\Throwable) {
                return false;
            }
        };
        $unreadable = [];
        $k = $this->db->driver()->quoteIdentifier('key');
        foreach ($this->db->select("SELECT {$k} AS name, value FROM site_settings") as $row) {
            $found = [];
            $value = (array) json_decode((string) $row['value'], true);
            array_walk_recursive($value, static function ($v) use (&$found): void {
                if (is_string($v) && str_starts_with($v, 'kx1:')) {
                    $found[] = $v;
                }
            });
            foreach ($found as $secret) {
                if (!$readable($secret)) {
                    $unreadable[] = (string) $row['name'];
                    break;
                }
            }
        }
        if ($this->db->tableExists('ai_connections')) {
            foreach ($this->db->select('SELECT name, api_key_encrypted FROM ai_connections') as $row) {
                if (!$readable((string) $row['api_key_encrypted'])) {
                    $unreadable[] = 'ai:' . $row['name'];
                }
            }
        }
        $reset = 0;
        if ($this->db->tableExists('user_mfa')) {
            $audit = new AuditTrail($this->db);
            foreach ($this->db->select('SELECT user_id, secret_encrypted FROM user_mfa') as $row) {
                if (!$readable((string) $row['secret_encrypted'])) {
                    $this->db->execute('DELETE FROM user_recovery_codes WHERE user_id = ?', [(int) $row['user_id']]);
                    $this->db->execute('DELETE FROM user_mfa WHERE user_id = ?', [(int) $row['user_id']]);
                    $audit->record(null, 'user.mfa_reset', 'user', (string) $row['user_id'], ['origin' => 'restore'], $ip, $ua);
                    $reset++;
                }
            }
        }
        return [array_values(array_unique($unreadable)), $reset];
    }
}
