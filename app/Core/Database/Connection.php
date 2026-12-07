<?php
declare(strict_types=1);

namespace Kalyx\Core\Database;

use PDO;
use PDOException;
use PDOStatement;
use Throwable;

defined('KALYX_ENTRY') || exit;

/**
 * Capa de acceso a datos (DAL) sobre PDO.
 *
 * - Prepared statements reales (ATTR_EMULATE_PREPARES = false) en todas las consultas.
 * - Conexión perezosa: no se abre hasta la primera consulta.
 * - Los identificadores dinámicos (tablas/columnas) se citan siempre vía el driver.
 * - Mismos tipos en los dos motores (ADR-0038): en MySQL/MariaDB las fechas (DATETIME en UTC)
 *   se devuelven con «+00:00» y los BOOLEAN como bool, igual que pdo_pgsql.
 */
final class Connection
{
    private ?PDO $pdo = null;
    private ?DriverInterface $driver = null;
    /** @var array{engine: string, version: string}|null */
    private ?array $server = null;

    /** @param array<string, mixed> $config driver, host, port, database, username, password */
    public function __construct(private readonly array $config)
    {
    }

    public function driver(): DriverInterface
    {
        return $this->driver ??= match ($this->config['driver'] ?? null) {
            'pgsql' => new PgsqlDriver(),
            'mysql' => new MysqlDriver(),
            null => throw new DatabaseException('Base de datos no configurada.'),
            default => throw new DatabaseException('Driver de base de datos no soportado.'),
        };
    }

    public function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        $driver = $this->driver();
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => 5,
        ] + $driver->options();

        try {
            $this->pdo = new PDO(
                $driver->dsn($this->config),
                (string) ($this->config['username'] ?? ''),
                (string) ($this->config['password'] ?? ''),
                $options
            );
        } catch (PDOException $e) {
            throw new DatabaseException('No se pudo conectar con la base de datos.', 0, $e);
        }
        $driver->afterConnect($this->pdo);
        return $this->pdo;
    }

    /**
     * Motor y versión reales del servidor: PostgreSQL, MySQL o MariaDB.
     *
     * @return array{engine: string, version: string}
     */
    public function server(): array
    {
        if ($this->server !== null) {
            return $this->server;
        }
        $raw = (string) $this->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
        if ($this->driver()->name() === 'pgsql') {
            return $this->server = ['engine' => 'PostgreSQL', 'version' => (string) preg_replace('/\s.*$/', '', $raw)];
        }
        $full = (string) $this->scalar('SELECT VERSION()');
        $maria = stripos($full, 'mariadb') !== false;
        preg_match('/\d+\.\d+(\.\d+)?/', $full, $m);
        return $this->server = ['engine' => $maria ? 'MariaDB' : 'MySQL', 'version' => $m[0] ?? $full];
    }

    public function tableExists(string $table): bool
    {
        return $this->driver()->tableExists($this, $table);
    }

    /** Bloqueo con nombre hasta el final de la transacción en curso (serializa operaciones críticas). */
    public function transactionLock(string $name): void
    {
        $this->driver()->transactionLock($this, $name);
    }

    /** Instante actual (o $at) listo para un parámetro de una columna de fecha y hora. */
    public function timestamp(?\DateTimeInterface $at = null): string
    {
        return $this->driver()->timestamp($at ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    /** @param array<int|string, mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $statement->bindValue(
                is_int($key) ? $key + 1 : ':' . ltrim($key, ':'),
                $value,
                match (true) {
                    is_int($value) => PDO::PARAM_INT,
                    is_bool($value) => PDO::PARAM_BOOL,
                    $value === null => PDO::PARAM_NULL,
                    default => PDO::PARAM_STR,
                }
            );
        }
        $statement->execute();
        return $statement;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $params = []): array
    {
        $statement = $this->run($sql, $params);
        $rows = $statement->fetchAll();
        $map = $this->typeMap($statement);
        return $map === [] ? $rows : array_map(static fn (array $row): array => self::normalize($row, $map), $rows);
    }

    /**
     * Recorre el resultado fila a fila (para resultados grandes), con los tipos normalizados.
     *
     * @param array<int|string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function cursor(string $sql, array $params = []): \Generator
    {
        $statement = $this->run($sql, $params);
        $map = $this->typeMap($statement);
        while (($row = $statement->fetch()) !== false) {
            yield $map === [] ? $row : self::normalize($row, $map);
        }
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function selectOne(string $sql, array $params = []): ?array
    {
        $statement = $this->run($sql, $params);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }
        $map = $this->typeMap($statement);
        return $map === [] ? $row : self::normalize($row, $map);
    }

    /** @param array<int|string, mixed> $params */
    public function scalar(string $sql, array $params = []): mixed
    {
        $statement = $this->run($sql, $params);
        $value = $statement->fetchColumn();
        if ($value === false) {
            return null;
        }
        $map = $this->typeMap($statement);
        return isset($map[0]) ? self::convert($value, $map[0]) : $value;
    }

    /**
     * Ejecuta una sentencia de escritura y devuelve las filas afectadas.
     *
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /**
     * Inserta una fila y devuelve el id generado.
     *
     * @param array<string, mixed> $data columna => valor
     */
    public function insert(string $table, array $data, string $idColumn = 'id'): int|string|null
    {
        if ($data === []) {
            throw new DatabaseException('insert() requiere al menos una columna.');
        }
        $driver = $this->driver();
        $columns = implode(', ', array_map($driver->quoteIdentifier(...), array_keys($data)));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));
        $sql = "INSERT INTO {$driver->quoteIdentifier($table)} ({$columns}) VALUES ({$placeholders})";

        if ($driver->supportsReturning()) {
            $id = $this->scalar($sql . ' RETURNING ' . $driver->quoteIdentifier($idColumn), array_values($data));
        } else {
            $this->run($sql, array_values($data));
            $id = $this->pdo()->lastInsertId();
        }
        return is_numeric($id) ? (int) $id : $id;
    }

    /**
     * Ejecuta $callback dentro de una transacción. Rollback automático ante cualquier excepción.
     *
     * @template T
     * @param callable(Connection): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            // Transacción ya abierta por el llamador: se integra en ella.
            return $callback($this);
        }
        $pdo->beginTransaction();
        try {
            $result = $callback($this);
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Ejecuta SQL sin parámetros (puede contener varias sentencias en PostgreSQL).
     * Uso exclusivo de MigrationRunner con archivos de confianza del repositorio.
     */
    public function exec(string $sql): void
    {
        $this->pdo()->exec($sql);
    }

    /**
     * Columnas a convertir en MySQL/MariaDB: índice => 'datetime' | 'bool'. En PostgreSQL, nada.
     *
     * @return array<int, string>
     */
    private function typeMap(PDOStatement $statement): array
    {
        if ($this->driver()->name() !== 'mysql') {
            return [];
        }
        $map = [];
        for ($i = 0, $n = $statement->columnCount(); $i < $n; $i++) {
            $meta = $statement->getColumnMeta($i) ?: [];
            $type = strtoupper((string) ($meta['native_type'] ?? ''));
            if ($type === 'DATETIME' || $type === 'TIMESTAMP') {
                $map[$i] = 'datetime';
            } elseif ($type === 'TINY' && (int) ($meta['len'] ?? 0) === 1) {
                $map[$i] = 'bool';
            }
        }
        return $map;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string> $map
     * @return array<string, mixed>
     */
    private static function normalize(array $row, array $map): array
    {
        $keys = array_keys($row);
        foreach ($map as $i => $type) {
            if (isset($keys[$i])) {
                $row[$keys[$i]] = self::convert($row[$keys[$i]], $type);
            }
        }
        return $row;
    }

    private static function convert(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }
        return $type === 'bool' ? (bool) $value : $value . '+00:00';
    }
}
