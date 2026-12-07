<?php
declare(strict_types=1);

namespace Kalyx\Core\Database;

use DateTimeInterface;
use PDOException;

defined('KALYX_ENTRY') || exit;

final class PgsqlDriver extends AbstractDriver
{
    public function name(): string
    {
        return 'pgsql';
    }

    public function dsn(array $config): string
    {
        $c = $this->validated($config, 5432);
        return "pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']};options='--client_encoding=UTF8'";
    }

    public function options(): array
    {
        return [];
    }

    public function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public function supportsReturning(): bool
    {
        return true;
    }

    public function timestamp(DateTimeInterface $at): string
    {
        return $at->format('Y-m-d\TH:i:s.uP');
    }

    public function jsonText(string $column, string $key): string
    {
        return "{$column} ->> '" . self::key($key) . "'";
    }

    public function jsonContains(string $column, array $path): string
    {
        $expr = $column;
        foreach ($path as $k) {
            $expr .= " -> '" . self::key((string) $k) . "'";
        }
        return "({$expr}) @> ?::jsonb";
    }

    public function jsonArrayElements(string $column, string $key, string $alias): string
    {
        $k = self::key($key);
        $a = self::key($alias);
        return "CROSS JOIN LATERAL jsonb_array_elements_text(CASE WHEN jsonb_typeof({$column} -> '{$k}') = 'array' THEN {$column} -> '{$k}' ELSE '[]'::jsonb END) AS {$a}(v)";
    }

    public function jsonAsText(string $column): string
    {
        return "{$column}::text";
    }

    public function castNumber(string $expression): string
    {
        return "({$expression})::numeric";
    }

    public function castInteger(string $expression): string
    {
        return "({$expression})::int";
    }

    public function daysAgo(): string
    {
        return 'CURRENT_TIMESTAMP - make_interval(days => ?)';
    }

    public function onConflictIgnore(array $conflict): string
    {
        // Sin destino: ignora el duplicado de cualquier clave única (también índices parciales),
        // igual que ON DUPLICATE KEY en MySQL.
        return 'ON CONFLICT DO NOTHING';
    }

    public function onConflictUpdate(array $conflict, array $update): string
    {
        $set = implode(', ', array_map(fn (string $c): string => $this->quoteIdentifier($c) . ' = EXCLUDED.' . $this->quoteIdentifier($c), $update));
        return 'ON CONFLICT (' . $this->columns($conflict) . ') DO UPDATE SET ' . $set;
    }

    public function forUpdateOf(string $alias): string
    {
        // PostgreSQL no admite FOR UPDATE sobre el lado nulo de un LEFT JOIN: solo esa tabla.
        return 'FOR UPDATE OF ' . self::key($alias);
    }

    public function transactionLock(Connection $db, string $name): void
    {
        // Bloqueo consultivo de transacción: se libera solo al confirmar o revertir.
        $db->scalar('SELECT pg_advisory_xact_lock(?)', [crc32('kalyx:' . $name)]);
    }

    public function tableExists(Connection $db, string $table): bool
    {
        return $db->scalar('SELECT to_regclass(?) IS NOT NULL', ['public.' . self::key($table)]) === true;
    }

    public function isUniqueViolation(PDOException $e): bool
    {
        return ($e->errorInfo[0] ?? (string) $e->getCode()) === '23505';
    }

    public function fullTextMatch(string $column): string
    {
        return "to_tsvector('simple', {$column}) @@ to_tsquery('simple', ?)";
    }

    public function fullTextRank(string $column): string
    {
        return "ts_rank_cd(to_tsvector('simple', {$column}), to_tsquery('simple', ?))";
    }

    public function vectorIndex(Connection $db): bool
    {
        return $db->scalar("SELECT to_regclass('public.kb_embeddings_hnsw_idx') IS NOT NULL AND EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'vector')") === true;
    }

    public function vectorDistance(string $column): string
    {
        // Misma expresión que el índice HNSW de la migración 0202.
        return "({$column}::vector(1024)) <=> CAST(? AS vector(1024))";
    }

    public function fullTextQuery(array $terms): string
    {
        return implode(' | ', array_map(static fn (string $t): string => self::term($t) . ':*', $terms));
    }

    private static function term(string $t): string
    {
        $t = (string) preg_replace('/[^\p{L}\p{N}]/u', '', $t);
        return $t === '' ? 'x' : $t;
    }
}
