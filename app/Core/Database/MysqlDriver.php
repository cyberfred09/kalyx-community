<?php
declare(strict_types=1);

namespace Kalyx\Core\Database;

use DateTimeInterface;
use DateTimeZone;
use PDO;
use PDOException;

defined('KALYX_ENTRY') || exit;

/**
 * MySQL 8.0+ y MariaDB 10.6+ (ADR-0038).
 *
 * - Sesión en UTC y modo estricto completo (sin truncar datos en silencio), utf8mb4 con
 *   intercalación binaria: igualdad y LIKE distinguen mayúsculas y acentos, como PostgreSQL.
 * - Fechas en DATETIME(6) en UTC: Connection les añade «+00:00» al leerlas.
 * - Una sola sentencia por llamada (MULTI_STATEMENTS desactivado): las migraciones se trocean.
 */
final class MysqlDriver extends AbstractDriver
{
    public const SQL_MODE = 'ONLY_FULL_GROUP_BY,STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
    public const COLLATION = 'utf8mb4_bin';

    public function name(): string
    {
        return 'mysql';
    }

    public function dsn(array $config): string
    {
        $c = $this->validated($config, 3306);
        return "mysql:host={$c['host']};port={$c['port']};dbname={$c['database']};charset=utf8mb4";
    }

    public function options(): array
    {
        return [
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
            // Nunca LOAD DATA LOCAL: un servidor malicioso (p. ej. indicado en el Wizard) no
            // puede pedir archivos de este servidor. Explícito, sin depender del valor por defecto.
            PDO::MYSQL_ATTR_LOCAL_INFILE => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE " . self::COLLATION
                . ", time_zone = '+00:00', sql_mode = '" . self::SQL_MODE . "'",
        ];
    }

    public function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    public function supportsReturning(): bool
    {
        return false;
    }

    public function timestamp(DateTimeInterface $at): string
    {
        return \DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    public function jsonText(string $column, string $key): string
    {
        $path = "'$.\"" . self::key($key) . "\"'";
        // JSON_UNQUOTE de un null JSON devuelve 'null': se traduce a NULL como ->> en PostgreSQL.
        return "(CASE WHEN JSON_TYPE(JSON_EXTRACT({$column}, {$path})) = 'NULL' THEN NULL ELSE JSON_UNQUOTE(JSON_EXTRACT({$column}, {$path})) END)";
    }

    public function jsonContains(string $column, array $path): string
    {
        $p = '$' . implode('', array_map(static fn ($k): string => '."' . self::key((string) $k) . '"', $path));
        return "COALESCE(JSON_CONTAINS(JSON_EXTRACT({$column}, '{$p}'), ?), 0) = 1";
    }

    public function jsonArrayElements(string $column, string $key, string $alias): string
    {
        $path = "'$.\"" . self::key($key) . "\"'";
        $a = self::key($alias);
        return "CROSS JOIN JSON_TABLE(CASE WHEN JSON_TYPE(JSON_EXTRACT({$column}, {$path})) = 'ARRAY' THEN JSON_EXTRACT({$column}, {$path}) ELSE JSON_ARRAY() END,"
            . " '$[*]' COLUMNS (v VARCHAR(1000) PATH '$')) AS {$a}";
    }

    public function jsonAsText(string $column): string
    {
        return "CAST({$column} AS CHAR)";
    }

    public function castNumber(string $expression): string
    {
        return "CAST({$expression} AS DECIMAL(30,10))";
    }

    public function castInteger(string $expression): string
    {
        return "CAST({$expression} AS SIGNED)";
    }

    public function daysAgo(): string
    {
        return 'CURRENT_TIMESTAMP(6) - INTERVAL ? DAY';
    }

    public function onConflictIgnore(array $conflict): string
    {
        // No INSERT IGNORE: convertiría en avisos también otros errores (claves foráneas, truncados).
        $c = $this->quoteIdentifier($conflict[0]);
        return "ON DUPLICATE KEY UPDATE {$c} = {$c}";
    }

    public function onConflictUpdate(array $conflict, array $update): string
    {
        return 'ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(
            fn (string $c): string => $this->quoteIdentifier($c) . ' = VALUES(' . $this->quoteIdentifier($c) . ')',
            $update
        ));
    }

    public function forUpdateOf(string $alias): string
    {
        // MariaDB no admite «OF»; bloquear también las filas unidas es inocuo aquí.
        return 'FOR UPDATE';
    }

    public function transactionLock(Connection $db, string $name): void
    {
        // Equivale a pg_advisory_xact_lock: el bloqueo de fila dura hasta el final de la transacción.
        $db->execute('INSERT INTO kalyx_locks (name) VALUES (?) ON DUPLICATE KEY UPDATE name = name', [substr($name, 0, 50)]);
    }

    public function tableExists(Connection $db, string $table): bool
    {
        return $db->scalar('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [self::key($table)]) !== null;
    }

    public function isUniqueViolation(PDOException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    public function fullTextMatch(string $column): string
    {
        return "MATCH({$column}) AGAINST (? IN BOOLEAN MODE)";
    }

    public function fullTextRank(string $column): string
    {
        return "MATCH({$column}) AGAINST (? IN BOOLEAN MODE)";
    }

    public function vectorIndex(Connection $db): bool
    {
        return false; // sin índice vectorial: la similitud se calcula en PHP
    }

    public function vectorDistance(string $column): string
    {
        throw new \LogicException('MySQL/MariaDB no tienen búsqueda vectorial en KALYX: comprueba vectorIndex().');
    }

    public function fullTextQuery(array $terms): string
    {
        return implode(' ', array_map(static fn (string $t): string => ((string) preg_replace('/[^\p{L}\p{N}]/u', '', $t) ?: 'x') . '*', $terms));
    }
}
