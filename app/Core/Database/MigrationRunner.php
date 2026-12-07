<?php
declare(strict_types=1);

namespace Kalyx\Core\Database;

defined('KALYX_ENTRY') || exit;

/**
 * Motor de migraciones SQL incrementales.
 *
 * - Lee database/migrations/{pgsql|mysql}/*.sql según el motor (ADR-0038), en orden
 *   lexicográfico (0001_, 0002_...). Las dos carpetas usan las mismas versiones.
 * - PostgreSQL: cada migración se aplica en su propia transacción junto con su registro en
 *   schema_migrations (DDL transaccional: todo o nada).
 * - MySQL/MariaDB: el DDL no es transaccional; el archivo se trocea en sentencias (admite
 *   DELIMITER para triggers) y se ejecutan en orden. Una sentencia precedida por
 *   «-- kalyx:optional» que el servidor no permite (p. ej. triggers sin SUPER con binlog)
 *   se omite y queda en warnings().
 * - Guarda el SHA-256 de cada archivo para detectar migraciones modificadas
 *   después de aplicarse.
 * - Bloqueo consultivo para impedir ejecuciones concurrentes (doble envío del Wizard).
 */
final class MigrationRunner
{
    private const TABLE = 'schema_migrations';
    private const LOCK_ID = 727_100_001;
    /** Errores de privilegios por los que se omite una sentencia opcional en MySQL/MariaDB. */
    private const OPTIONAL_ERRORS = [1142, 1227, 1370, 1419];

    private ?string $engineDirectory = null;
    /** @var list<string> */
    private array $warnings = [];

    /**
     * @param string $directory database/migrations (se usa su subcarpeta del motor si existe).
     * No toca la conexión al construirse: sin instalar todavía no hay base de datos configurada.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly string $directory,
    ) {
    }

    private function directory(): string
    {
        if ($this->engineDirectory === null) {
            $engine = rtrim($this->directory, '/') . '/' . $this->db->driver()->name();
            $this->engineDirectory = is_dir($engine) ? $engine : rtrim($this->directory, '/');
        }
        return $this->engineDirectory;
    }

    /** @return list<string> sentencias opcionales omitidas en la última ejecución */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** @return array<string, string> versión => ruta, ordenado */
    public function available(): array
    {
        $files = [];
        foreach (glob($this->directory() . '/*.sql') ?: [] as $file) {
            $files[basename($file, '.sql')] = $file;
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    /** @return array<string, string> versión => checksum registrado */
    public function applied(): array
    {
        if (!$this->tableExists()) {
            return [];
        }
        $rows = $this->db->select('SELECT version, checksum FROM ' . self::TABLE . ' ORDER BY version');
        return array_column($rows, 'checksum', 'version');
    }

    /**
     * Migraciones pendientes hasta $target incluido (null = todas).
     *
     * @return array<string, string> versión => ruta
     */
    public function pending(?string $target = null): array
    {
        $applied = $this->applied();
        return array_filter(
            $this->available(),
            static fn (string $version): bool => !isset($applied[$version])
                && ($target === null || strcmp($version, $target) <= 0),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Aplica las migraciones pendientes hasta $target.
     *
     * @return list<string> versiones aplicadas en esta ejecución
     */
    public function migrate(?string $target = null): array
    {
        if ($target !== null && !isset($this->available()[$target])) {
            throw new DatabaseException("La migración objetivo '{$target}' no existe.");
        }

        $this->warnings = [];
        $this->lock();
        try {
            $this->ensureTable();
            $done = [];
            foreach ($this->pending($target) as $version => $file) {
                $sql = (string) file_get_contents($file);
                try {
                    if ($this->db->driver()->name() === 'pgsql') {
                        $this->db->transaction(function (Connection $db) use ($sql, $version, $file): void {
                            $db->exec($sql);
                            $this->record($version, $file);
                        });
                    } else {
                        foreach (self::statements($sql) as [$statement, $optional]) {
                            $this->runStatement($version, $statement, $optional);
                        }
                        $this->record($version, $file);
                    }
                } catch (\PDOException $e) {
                    throw new DatabaseException("Error al aplicar la migración {$version}: " . $e->getMessage(), 0, $e);
                }
                $done[] = $version;
            }
            return $done;
        } finally {
            $this->unlock();
        }
    }

    /**
     * Migraciones aplicadas cuyo archivo ha cambiado o ya no existe.
     *
     * @return array<string, string> versión => 'modified' | 'missing'
     */
    public function drift(): array
    {
        $available = $this->available();
        $drift = [];
        foreach ($this->applied() as $version => $checksum) {
            if (!isset($available[$version])) {
                $drift[$version] = 'missing';
            } elseif (!hash_equals($checksum, (string) hash_file('sha256', $available[$version]))) {
                $drift[$version] = 'modified';
            }
        }
        return $drift;
    }

    /**
     * Trocea un archivo de MySQL en sentencias. Una sentencia termina en una línea que acaba en
     * el delimitador vigente («;» o el de DELIMITER). Las líneas de comentario se descartan,
     * salvo «-- kalyx:optional», que marca la sentencia siguiente.
     *
     * @return list<array{0: string, 1: bool}> [sentencia, opcional]
     */
    public static function statements(string $sql): array
    {
        $out = [];
        $delimiter = ';';
        $buffer = '';
        $optional = false;
        foreach (preg_split('/\R/', $sql) ?: [] as $line) {
            $trim = trim($line);
            if ($buffer === '' && preg_match('/^DELIMITER\s+(\S+)$/i', $trim, $m)) {
                $delimiter = $m[1];
                continue;
            }
            if ($buffer === '' && ($trim === '' || str_starts_with($trim, '--'))) {
                $optional = $optional || str_starts_with($trim, '-- kalyx:optional');
                continue;
            }
            $buffer .= $line . "\n";
            // El fin se busca sin el comentario final de la línea («id INT, -- nota;»).
            $code = rtrim((string) preg_replace('/(^|\s)--(\s.*)?$/', '', $trim));
            if ($code !== '' && str_ends_with($code, $delimiter)) {
                $statement = trim(substr(rtrim($buffer), 0, -strlen($delimiter)));
                if ($statement !== '') {
                    $out[] = [$statement, $optional];
                }
                $buffer = '';
                $optional = false;
            }
        }
        if (trim($buffer) !== '') {
            $out[] = [trim($buffer), $optional];
        }
        return $out;
    }

    private function runStatement(string $version, string $statement, bool $optional): void
    {
        try {
            $this->db->exec($statement);
        } catch (\PDOException $e) {
            if (!$optional || !in_array((int) ($e->errorInfo[1] ?? 0), self::OPTIONAL_ERRORS, true)) {
                throw $e;
            }
            $first = strtok($statement, "\n");
            $this->warnings[] = "{$version}: omitida por falta de privilegios ({$first})";
        }
    }

    private function record(string $version, string $file): void
    {
        $this->db->execute(
            'INSERT INTO ' . self::TABLE . ' (version, checksum) VALUES (?, ?)',
            [$version, hash_file('sha256', $file)]
        );
    }

    private function tableExists(): bool
    {
        return $this->db->tableExists(self::TABLE);
    }

    private function ensureTable(): void
    {
        // Sin CREATE si ya existe: en MySQL cualquier DDL confirma la transacción abierta.
        if ($this->tableExists()) {
            return;
        }
        $timestamp = $this->db->driver()->name() === 'pgsql' ? 'TIMESTAMP WITH TIME ZONE' : 'DATETIME(6)';
        $now = $this->db->driver()->name() === 'pgsql' ? 'CURRENT_TIMESTAMP' : 'CURRENT_TIMESTAMP(6)';
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
                version VARCHAR(100) PRIMARY KEY,
                checksum CHAR(64) NOT NULL,
                applied_at ' . $timestamp . ' NOT NULL DEFAULT ' . $now . '
            )'
        );
    }

    private function lock(): void
    {
        if ($this->db->driver()->name() === 'pgsql') {
            $this->db->scalar('SELECT pg_advisory_lock(' . self::LOCK_ID . ')');
        } else {
            $this->db->scalar("SELECT GET_LOCK('kalyx_migrations', 30)");
        }
    }

    private function unlock(): void
    {
        if ($this->db->driver()->name() === 'pgsql') {
            $this->db->scalar('SELECT pg_advisory_unlock(' . self::LOCK_ID . ')');
        } else {
            $this->db->scalar("SELECT RELEASE_LOCK('kalyx_migrations')");
        }
    }
}
