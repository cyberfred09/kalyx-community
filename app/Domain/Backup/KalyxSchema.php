<?php
declare(strict_types=1);

namespace Kalyx\Domain\Backup;

use Kalyx\Core\Database\Connection;

defined('KALYX_ENTRY') || exit;

/**
 * Esquema de KALYX visto desde las copias (ADR-0050): qué tablas son suyas (las que crean sus
 * migraciones y existen; nunca las de otra aplicación que comparta la base de datos), en qué
 * orden se cargan por sus claves foráneas, sus claves primarias y el tipo de cada columna.
 */
final class KalyxSchema
{
    /**
     * Tablas de KALYX en orden de dependencias (las referenciadas antes). Salen de las
     * migraciones del motor y se filtran por las que existen.
     *
     * @param list<string> $excluded
     * @return list<string>
     */
    public static function tables(string $root, Connection $db, array $excluded = []): array
    {
        $dir = $root . '/database/migrations/' . ($db->driver()->name() === 'pgsql' ? 'pgsql' : 'mysql');
        $names = [];
        foreach (glob($dir . '/*.sql') ?: [] as $file) {
            preg_match_all('/^\s*CREATE TABLE (?:IF NOT EXISTS )?([a-z][a-z0-9_]{0,62})\b/mi', (string) file_get_contents($file), $m);
            foreach ($m[1] as $name) {
                $names[strtolower($name)] = true;
            }
        }
        $tables = array_values(array_filter(array_keys($names), static fn (string $t): bool => !in_array($t, $excluded, true) && $db->tableExists($t)));
        return self::dependencyOrder($db, $tables);
    }

    /**
     * @param list<string> $tables
     * @return list<string>
     */
    public static function dependencyOrder(Connection $db, array $tables): array
    {
        $deps = array_fill_keys($tables, []);
        $rows = $db->driver()->name() === 'pgsql'
            ? $db->select(
                "SELECT kcu.table_name AS child, ccu.table_name AS parent
                   FROM information_schema.referential_constraints rc
                   JOIN information_schema.key_column_usage kcu ON kcu.constraint_name = rc.constraint_name AND kcu.constraint_schema = rc.constraint_schema
                   JOIN information_schema.key_column_usage ccu ON ccu.constraint_name = rc.unique_constraint_name AND ccu.constraint_schema = rc.unique_constraint_schema
                  WHERE rc.constraint_schema = current_schema()")
            // En MySQL la tabla referenciada viene en la propia key_column_usage.
            : $db->select("SELECT table_name AS child, referenced_table_name AS parent FROM information_schema.key_column_usage
                                  WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL");
        foreach ($rows as $row) {
            $child = strtolower((string) $row['child']);
            $parent = strtolower((string) $row['parent']);
            if (isset($deps[$child], $deps[$parent]) && $child !== $parent) {
                $deps[$child][$parent] = true;
            }
        }
        $ordered = [];
        $visit = function (string $t, array $stack) use (&$visit, &$ordered, $deps): void {
            if (isset($ordered[$t]) || isset($stack[$t])) {
                return;
            }
            $stack[$t] = true;
            foreach (array_keys($deps[$t]) as $parent) {
                $visit($parent, $stack);
            }
            $ordered[$t] = true;
        };
        sort($tables);
        foreach ($tables as $t) {
            $visit($t, []);
        }
        return array_keys($ordered);
    }

    /** @return list<string> columnas de la clave primaria, en orden */
    public static function primaryKey(Connection $db, string $table): array
    {
        $schema = $db->driver()->name() === 'pgsql' ? 'current_schema()' : 'DATABASE()';
        $rows = $db->select(
            "SELECT kcu.column_name AS col FROM information_schema.table_constraints tc
               JOIN information_schema.key_column_usage kcu ON kcu.constraint_name = tc.constraint_name AND kcu.table_schema = tc.table_schema AND kcu.table_name = tc.table_name
              WHERE tc.constraint_type = 'PRIMARY KEY' AND tc.table_name = ? AND tc.table_schema = {$schema}
              ORDER BY kcu.ordinal_position",
            [$table]
        );
        return array_map(static fn (array $r): string => (string) $r['col'], $rows);
    }

    /**
     * Columnas reales de una tabla con su tipo simplificado, para validar y convertir las filas
     * de una copia (B9): 'ts' (fecha y hora), 'bool', 'json', 'generated' (se calcula sola) u 'other'.
     *
     * @return array<string, string>
     */
    public static function columns(Connection $db, string $table): array
    {
        $schema = $db->driver()->name() === 'pgsql' ? 'current_schema()' : 'DATABASE()';
        $out = [];
        $sql = $db->driver()->name() === 'pgsql'
            ? "SELECT column_name AS col, data_type AS type, data_type AS ctype, is_generated AS gen FROM information_schema.columns WHERE table_name = ? AND table_schema = {$schema} ORDER BY ordinal_position"
            : "SELECT column_name AS col, data_type AS type, column_type AS ctype, extra AS gen FROM information_schema.columns WHERE table_name = ? AND table_schema = {$schema} ORDER BY ordinal_position";
        foreach ($db->select($sql, [$table]) as $row) {
            $type = strtolower((string) $row['type']);
            $ctype = strtolower((string) $row['ctype']);
            $gen = strtoupper((string) $row['gen']);
            $out[(string) $row['col']] = match (true) {
                // Columnas generadas (p. ej. default_region en MySQL): ni se copian ni se cargan. Ojo: MySQL 8
                // marca «DEFAULT_GENERATED» las que tienen un DEFAULT con expresión (CURRENT_TIMESTAMP), y esas
                // sí se copian: si no, al restaurar las fechas pasarían a la hora de la restauración.
                $gen === 'ALWAYS' || str_contains($gen, 'VIRTUAL GENERATED') || str_contains($gen, 'STORED GENERATED') => 'generated',
                str_starts_with($type, 'timestamp') || $type === 'datetime' => 'ts',
                $type === 'boolean' || $ctype === 'tinyint(1)' => 'bool',
                $type === 'json' || $type === 'jsonb' => 'json',
                default => 'other',
            };
        }
        return $out;
    }
}
