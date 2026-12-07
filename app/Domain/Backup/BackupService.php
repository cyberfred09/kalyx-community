<?php
declare(strict_types=1);

namespace Kalyx\Domain\Backup;

use Kalyx\Core\Application;
use Kalyx\Core\Config;
use Kalyx\Core\Database\Connection;
use Kalyx\Core\Database\MigrationRunner;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Site\SiteIdentity;
use Kalyx\Domain\Site\SiteProfile;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Copias de seguridad (ADR-0050, B1–B5, B9): crear por pasos, listar, descargar y borrar.
 *
 * - La base de datos se exporta entera en el primer paso, en una transacción de solo lectura
 *   con lectura repetible: es coherente entre tablas. Los medios van en los pasos siguientes.
 * - Solo las tablas de KALYX (las que crean sus migraciones y existen): nunca las de otra
 *   aplicación que comparta la base de datos. Sin sesiones, enlaces de recuperación, subidas a
 *   medias ni la tabla de migraciones.
 * - El trabajo a medias vive en storage/backups/.job-<id>/ (0700), con el estado del cifrado; se
 *   borra al terminar o, si se abandona, en la tarea diaria.
 */
final class BackupService
{
    public const KEEP = 'backup.keep';
    public const KEEP_DEFAULT = 5;
    public const STEP_SECONDS = 10.0;
    private const EXCLUDED = ['schema_migrations', 'password_resets', 'kalyx_locks', 'media_uploads'];
    public const FILE_PATTERN = '/^kalyx-[a-z0-9-]{1,40}-\d{8}-\d{6}\.kxb$/D';

    public function __construct(
        private readonly Application $app,
        private readonly Connection $db,
        private readonly AuditTrail $audit,
        private readonly SiteSettings $settings,
        private readonly SiteProfile $profile,
        private readonly SiteIdentity $identity,
        private readonly Config $config,
        private readonly MigrationRunner $migrations,
    ) {
    }

    public function directory(): string
    {
        $dir = $this->app->root() . '/storage/backups';
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        return $dir;
    }

    /** @return list<string> tablas de KALYX en orden de dependencias (KalyxSchema) */
    public function tables(): array
    {
        return KalyxSchema::tables($this->app->root(), $this->db, self::EXCLUDED);
    }

    /** @return list<string> */
    public function primaryKey(string $table): array
    {
        return KalyxSchema::primaryKey($this->db, $table);
    }

    /** Tamaño de los medios que irían en la copia. */
    public function mediaSize(): int
    {
        return array_sum(array_map(static fn (array $f): int => $f[2], $this->mediaFiles()));
    }

    /** @return list<array{0: string, 1: string, 2: int}> [nombre en la copia, ruta, tamaño] */
    private function mediaFiles(bool $media = true): array
    {
        $out = [];
        // Los comprobantes de los pedidos van siempre: son datos de los pedidos, no medios (C11, ADR-0050).
        // Los archivos de los productos digitales y los originales privados de la base de
        // conocimiento, con los medios: pueden pesar mucho (v2.1, D3; V3-b2).
        $dirs = ($media ? ['public' => $this->app->root() . '/public/media', 'private' => $this->app->root() . '/storage/media',
            'downloads' => $this->app->root() . '/storage/app/downloads', 'knowledge' => $this->app->root() . '/storage/app/knowledge'] : [])
            + ['receipts' => $this->app->root() . '/storage/app/receipts'];
        foreach ($dirs as $kind => $base) {
            if (!is_dir($base)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                /** @var \SplFileInfo $file */
                if (!$file->isFile() || $file->isLink()) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
                $name = 'files/' . $kind . '/' . $relative;
                if (preg_match(BackupFile::NAME_PATTERN, $name)) {
                    $out[] = [$name, $file->getPathname(), (int) $file->getSize()];
                }
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
        return $out;
    }

    /**
     * Empieza una copia (B3). Devuelve el id del trabajo; el trabajo se hace con step().
     *
     * @param array<string, mixed> $actor
     */
    public function start(?array $actor, string $passphrase, string $confirm, bool $media, bool $key, bool $automatic = false): string
    {
        if (mb_strlen($passphrase) < BackupFile::MIN_PASSPHRASE) {
            throw new BackupException(t('La frase de paso tiene que tener al menos {n} caracteres.', ['n' => BackupFile::MIN_PASSPHRASE]));
        }
        if (!hash_equals($passphrase, $confirm)) {
            throw new BackupException(t('Las frases de paso no coinciden.'));
        }
        $dir = $this->directory();
        $needed = (int) (($media ? $this->mediaSize() : 0) * 1.1) + 50 * 1048576;
        $free = @disk_free_space($dir);
        if ($free !== false && $free < $needed) {
            throw new BackupException(t('No hay espacio libre suficiente en el servidor para la copia (hacen falta unos {mb} MB).', ['mb' => (int) ceil($needed / 1048576)]));
        }
        $id = bin2hex(random_bytes(8));
        $jobDir = $dir . '/.job-' . $id;
        if (!@mkdir($jobDir, 0700)) {
            throw new BackupException(t('No se puede escribir la copia en el servidor.'));
        }
        try {
            $file = BackupFile::create($jobDir . '/out.kxb', $passphrase);
        } catch (\Throwable $e) {
            self::removeDir($jobDir);
            throw $e;
        }
        $this->saveJob($id, [
            'id' => $id, 'started' => time(), 'actor' => $actor === null ? null : (int) $actor['id'],
            'actor_email' => $actor === null ? 'cli' : (string) $actor['email'],
            'media' => $media, 'key' => $key, 'automatic' => $automatic, 'phase' => 'db', 'files' => [], 'file_index' => 0, 'file_offset' => 0,
            'hash' => null, 'index' => [], 'writer' => $file->state(),
        ]);
        return $id;
    }

    /**
     * Avanza un trabajo durante como mucho $budget segundos (null = hasta terminar).
     *
     * @return array{phase: string, files_done: int, files_total: int, finished: bool, name: string|null}
     */
    public function step(string $id, ?float $budget = self::STEP_SECONDS, string $ip = '', string $ua = ''): array
    {
        $job = $this->loadJob($id);
        $deadline = $budget === null ? null : microtime(true) + $budget;
        $out = BackupFile::resume($job['writer']);
        $jobDir = $this->directory() . '/.job-' . $id;
        if ($job['phase'] === 'db') {
            $this->exportDatabase($job, $out, $jobDir);
            $job['phase'] = 'files';
        }
        if ($job['phase'] === 'files') {
            $files = $job['files'];
            $progressed = false; // cada paso avanza al menos un trozo, por corto que sea el plazo
            while ($job['file_index'] < count($files) && (!$progressed || $deadline === null || microtime(true) < $deadline)) {
                [$name, $path, $size] = $files[$job['file_index']];
                if ($job['file_offset'] === 0) {
                    $out->beginEntry($name, $size);
                    $hash = hash_init('sha256');
                } else {
                    $hash = unserialize(base64_decode((string) $job['hash'], true), ['allowed_classes' => [\HashContext::class]]);
                }
                $in = @fopen($path, 'rb');
                if ($in === false || fseek($in, $job['file_offset']) !== 0) {
                    throw new BackupException(t('No se puede leer el archivo {f}.', ['f' => $name]));
                }
                while ($job['file_offset'] < $size && (!$progressed || $deadline === null || microtime(true) < $deadline)) {
                    $piece = (string) fread($in, (int) min(BackupFile::CHUNK, $size - $job['file_offset']));
                    if ($piece === '') {
                        fclose($in);
                        throw new BackupException(t('El archivo {f} ha cambiado durante la copia: vuelve a empezarla.', ['f' => $name]));
                    }
                    hash_update($hash, $piece);
                    $out->write($piece);
                    $job['file_offset'] += strlen($piece);
                    $progressed = true;
                }
                fclose($in);
                if ($job['file_offset'] >= $size) {
                    $job['index'][$name] = ['sha256' => hash_final($hash), 'size' => $size];
                    $job['file_index']++;
                    $job['file_offset'] = 0;
                    $job['hash'] = null;
                } else {
                    $job['hash'] = base64_encode(serialize($hash));
                }
            }
            if ($job['file_index'] >= count($files)) {
                $job['phase'] = 'finish';
            }
        }
        $name = null;
        if ($job['phase'] === 'finish') {
            if ($job['key']) {
                $this->addBlob($out, $job, 'app-key', (string) $this->config->get('app.key', ''));
            }
            $index = json_encode($job['index'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $out->beginEntry('index.json', strlen($index));
            $out->write($index);
            $out->finish();
            $name = $this->complete($job, $jobDir, $ip, $ua);
            return ['phase' => 'done', 'files_done' => count($job['files']), 'files_total' => count($job['files']), 'finished' => true, 'name' => $name];
        }
        $job['writer'] = $out->state();
        $this->saveJob($id, $job);
        return ['phase' => $job['phase'], 'files_done' => (int) $job['file_index'], 'files_total' => count($job['files']), 'finished' => false, 'name' => null];
    }

    /** @param array<string, mixed> $job */
    private function exportDatabase(array &$job, BackupFile $out, string $jobDir): void
    {
        $tables = $this->tables();
        $counts = [];
        $pdo = $this->db->pdo();
        // Si ya hay una transacción abierta (p. ej. la de los tests), se lee dentro de ella: abrir
        // otra o hacer COMMIT confirmaría la de quien llama.
        $own = !$pdo->inTransaction();
        if ($own && $this->db->driver()->name() === 'pgsql') {
            $pdo->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
        } elseif ($own) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('START TRANSACTION READ ONLY');
        }
        try {
            $applied = $this->migrations->applied();
            $schema = $applied === [] ? '' : (string) array_key_last($applied);
            foreach ($tables as $table) {
                $pk = $this->primaryKey($table);
                $d = $this->db->driver();
                $order = $pk === [] ? '' : ' ORDER BY ' . implode(', ', array_map($d->quoteIdentifier(...), $pk));
                // Sin columnas generadas: dependen del motor y se recalculan al cargar.
                $cols = array_keys(array_filter(KalyxSchema::columns($this->db, $table), static fn (string $type): bool => $type !== 'generated'));
                $tmp = $jobDir . '/' . $table . '.jsonl';
                $fh = fopen($tmp, 'wb');
                $n = 0;
                foreach ($this->db->cursor('SELECT ' . implode(', ', array_map($d->quoteIdentifier(...), $cols)) . ' FROM ' . $d->quoteIdentifier($table) . $order) as $row) {
                    fwrite($fh, json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n");
                    $n++;
                }
                fclose($fh);
                $counts[$table] = $n;
            }
            if ($own) {
                $pdo->exec('COMMIT');
            }
        } catch (\Throwable $e) {
            if ($own) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        }
        $files = $this->mediaFiles((bool) $job['media']);
        $manifest = [
            'format' => 1,
            'kalyx_version' => Application::VERSION,
            'schema_version' => $schema,
            'engine' => $this->db->driver()->name(),
            'created_at' => gmdate('c'),
            'site_name' => $this->profile->name(),
            'site_url' => $this->identity->url(),
            'media' => $job['media'],
            'receipts' => true,
            'downloads' => (bool) $job['media'],
            'knowledge' => (bool) $job['media'],
            'app_key' => $job['key'],
            'tables' => $counts,
            'files' => count($files),
            'files_bytes' => array_sum(array_map(static fn (array $f): int => $f[2], $files)),
        ];
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $out->beginEntry('manifest.json', strlen($json));
        $out->write($json);
        foreach ($tables as $table) {
            $tmp = $jobDir . '/' . $table . '.jsonl';
            $size = (int) filesize($tmp);
            $out->beginEntry('data/' . $table . '.jsonl', $size);
            $hash = hash_init('sha256');
            $fh = fopen($tmp, 'rb');
            while (($piece = fread($fh, BackupFile::CHUNK)) !== false && $piece !== '') {
                hash_update($hash, $piece);
                $out->write($piece);
            }
            fclose($fh);
            @unlink($tmp);
            $job['index']['data/' . $table . '.jsonl'] = ['sha256' => hash_final($hash), 'size' => $size];
        }
        $job['files'] = $files;
        $job['manifest'] = $manifest;
    }

    /** @param array<string, mixed> $job */
    private function addBlob(BackupFile $out, array &$job, string $name, string $bytes): void
    {
        $out->beginEntry($name, strlen($bytes));
        $out->write($bytes);
        $job['index'][$name] = ['sha256' => hash('sha256', $bytes), 'size' => strlen($bytes)];
    }

    /** @param array<string, mixed> $job */
    private function complete(array $job, string $jobDir, string $ip, string $ua): string
    {
        $ascii = function_exists('iconv') ? (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $this->profile->name()) : $this->profile->name();
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
        $slug = substr($slug === '' ? 'sitio' : $slug, 0, 40);
        $name = 'kalyx-' . $slug . '-' . gmdate('Ymd-His') . '.kxb';
        $final = $this->directory() . '/' . $name;
        if (!@rename($jobDir . '/out.kxb', $final)) {
            throw new BackupException(t('No se puede escribir la copia en el servidor.'));
        }
        $size = (int) filesize($final);
        $meta = ['name' => $name, 'size' => $size, 'created_at' => gmdate('c'), 'actor' => $job['actor'], 'actor_email' => $job['actor_email'],
            'media' => $job['media'], 'key' => $job['key'], 'automatic' => !empty($job['automatic']), 'kalyx_version' => Application::VERSION,
            'schema_version' => (string) ($job['manifest']['schema_version'] ?? ''), 'engine' => $this->db->driver()->name()];
        file_put_contents($final . '.json', json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @chmod($final . '.json', 0600);
        self::removeDir($jobDir);
        $this->audit->record($job['actor'], 'system.backup_created', 'backup', $name,
            ['size' => $size, 'media' => $job['media'], 'app_key' => $job['key'], 'origin' => $job['actor'] === null ? 'cli' : 'panel'], $ip, $ua);
        // La copia automática previa a una restauración no aplica la retención: podría borrar
        // justo la copia que se va a restaurar.
        if (empty($job['automatic'])) {
            $this->applyRetention();
        }
        return $name;
    }

    // ------------------------------------------------------------ Subidas para restaurar (B6)

    /** Ruta de una copia subida por trozos, o null. */
    public function uploadPath(string $id): ?string
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
            return null;
        }
        $path = $this->directory() . '/.upload-' . $id . '.kxb';
        return is_file($path) ? $path : null;
    }

    /** Añade un trozo a una subida; el primero (sin id, desplazamiento 0) la crea. */
    public function appendUpload(?string $id, int $offset, string $chunk): string
    {
        if ($id === null) {
            if ($offset !== 0) {
                throw new BackupException(t('La subida no ha empezado bien: vuelve a intentarlo.'));
            }
            $id = bin2hex(random_bytes(8));
            $path = $this->directory() . '/.upload-' . $id . '.kxb';
            touch($path);
            @chmod($path, 0600);
        } elseif (($path = $this->uploadPath($id)) === null) {
            throw new BackupException(t('La subida no ha empezado bien: vuelve a intentarlo.'));
        }
        clearstatcache(true, $path);
        if ((int) filesize($path) !== $offset) {
            throw new BackupException(t('La subida se ha desordenado: vuelve a intentarlo.'));
        }
        $free = @disk_free_space($this->directory());
        if ($free !== false && $free < strlen($chunk) + 50 * 1048576) {
            throw new BackupException(t('No hay espacio libre suficiente en el servidor.'));
        }
        if (file_put_contents($path, $chunk, FILE_APPEND | LOCK_EX) === false) {
            throw new BackupException(t('No se puede escribir la copia en el servidor.'));
        }
        return $id;
    }

    /**
     * Guarda el resultado de una restauración para avisar en el escritorio de las claves que
     * hay que volver a escribir (B7). No incluye ningún secreto.
     *
     * @param array{unreadable: list<string>, mfa_reset: int, audit_ok: bool} $result
     */
    public function rememberRestore(array $result, string $safety): void
    {
        $this->settings->set('backup.restore_notice', ['at' => time(), 'unreadable' => $result['unreadable'], 'mfa_reset' => $result['mfa_reset'],
            'audit_ok' => $result['audit_ok'], 'safety' => $safety], null);
    }

    /** @return array{at: int, unreadable: list<string>, mfa_reset: int, audit_ok: bool, safety: string}|null aviso de los últimos 7 días */
    public function restoreNotice(): ?array
    {
        $n = $this->settings->get('backup.restore_notice');
        return is_array($n) && (int) ($n['at'] ?? 0) > time() - 7 * 86400 ? $n : null;
    }

    /** @return list<array<string, mixed>> copias guardadas, de la más reciente a la más antigua */
    public function list(): array
    {
        $out = [];
        foreach (glob($this->directory() . '/kalyx-*.kxb') ?: [] as $path) {
            $name = basename($path);
            if (!preg_match(self::FILE_PATTERN, $name)) {
                continue;
            }
            $meta = json_decode((string) @file_get_contents($path . '.json'), true);
            $out[] = (is_array($meta) ? $meta : []) + ['name' => $name, 'size' => (int) filesize($path), 'created_at' => gmdate('c', (int) filemtime($path))];
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) $b['name'], (string) $a['name']) ?: strcmp((string) $b['created_at'], (string) $a['created_at']));
        return $out;
    }

    /** Ruta de una copia guardada, o null si el nombre no es válido o no existe (sin rutas del cliente). */
    public function path(string $name): ?string
    {
        if (!preg_match(self::FILE_PATTERN, $name)) {
            return null;
        }
        $path = $this->directory() . '/' . $name;
        return is_file($path) ? $path : null;
    }

    public function delete(?int $actorId, string $name, string $ip, string $ua): bool
    {
        $path = $this->path($name);
        if ($path === null) {
            return false;
        }
        @unlink($path);
        @unlink($path . '.json');
        $this->audit->record($actorId, 'system.backup_deleted', 'backup', $name, null, $ip, $ua);
        return true;
    }

    public function recordDownload(?int $actorId, string $name, string $ip, string $ua): void
    {
        $this->audit->record($actorId, 'system.backup_downloaded', 'backup', $name, null, $ip, $ua);
    }

    public function keep(): int
    {
        $keep = $this->settings->get(self::KEEP);
        return is_int($keep) && $keep >= 1 && $keep <= 20 ? $keep : self::KEEP_DEFAULT;
    }

    public function setKeep(int $actorId, int $keep, string $ip, string $ua): void
    {
        if ($keep < 1 || $keep > 20) {
            throw new BackupException(t('Se pueden conservar entre 1 y 20 copias.'));
        }
        $old = $this->keep();
        if ($old !== $keep) {
            $this->db->transaction(function () use ($actorId, $old, $keep, $ip, $ua): void {
                $this->settings->set(self::KEEP, $keep, $actorId);
                $this->audit->record($actorId, 'settings.updated', 'setting', self::KEEP, ['keep' => [$old, $keep]], $ip, $ua);
            });
            $this->applyRetention();
        }
    }

    /** Borra las copias más antiguas que sobran (B4). */
    public function applyRetention(): int
    {
        $removed = 0;
        foreach (array_slice($this->list(), $this->keep()) as $old) {
            @unlink($this->directory() . '/' . $old['name']);
            @unlink($this->directory() . '/' . $old['name'] . '.json');
            $removed++;
        }
        return $removed;
    }

    /** ¿Hay un trabajo en curso (de menos de 24 h)? */
    public function running(): ?string
    {
        foreach (glob($this->directory() . '/.job-*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) > time() - 86400 && preg_match('/\.job-([a-f0-9]{16})$/', $dir, $m) && is_file($dir . '/job.json')) {
                return $m[1];
            }
        }
        return null;
    }

    /** Tarea diaria: trabajos abandonados de más de 24 h. */
    public function purgeStale(): int
    {
        $removed = 0;
        foreach ([...(glob($this->directory() . '/.job-*', GLOB_ONLYDIR) ?: []), ...(glob($this->directory() . '/.restore-*', GLOB_ONLYDIR) ?: [])] as $dir) {
            if (filemtime($dir) < time() - 86400) {
                self::removeDir($dir);
                $removed++;
            }
        }
        foreach (glob($this->directory() . '/.upload-*.kxb') ?: [] as $file) {
            if (filemtime($file) < time() - 86400) {
                @unlink($file);
                $removed++;
            }
        }
        return $removed;
    }

    public function cancel(string $id): void
    {
        if (preg_match('/^[a-f0-9]{16}$/', $id)) {
            self::removeDir($this->directory() . '/.job-' . $id);
        }
    }

    /** @return array<string, mixed> */
    private function loadJob(string $id): array
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
            throw new BackupException(t('Esa copia ya no está en curso.'));
        }
        $job = json_decode((string) @file_get_contents($this->directory() . '/.job-' . $id . '/job.json'), true);
        if (!is_array($job)) {
            throw new BackupException(t('Esa copia ya no está en curso.'));
        }
        return $job;
    }

    /** @param array<string, mixed> $job */
    private function saveJob(string $id, array $job): void
    {
        $path = $this->directory() . '/.job-' . $id . '/job.json';
        file_put_contents($path, json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @chmod($path, 0600);
        @touch(dirname($path));
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            /** @var \SplFileInfo $f */
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
