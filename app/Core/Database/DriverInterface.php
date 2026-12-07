<?php
declare(strict_types=1);

namespace Kalyx\Core\Database;

use DateTimeInterface;
use PDO;
use PDOException;

defined('KALYX_ENTRY') || exit;

/**
 * Motor de base de datos y su dialecto SQL (ADR-0038). El código de dominio no escribe SQL
 * propio de un motor: pide aquí las piezas que cambian entre PostgreSQL y MySQL/MariaDB.
 *
 * Las claves JSON que reciben estos métodos se validan (letras, dígitos y _) y se incrustan
 * como literal; nunca proceden del usuario sin esa validación.
 */
interface DriverInterface
{
    /** Identificador del motor: 'pgsql' | 'mysql' (también MariaDB). */
    public function name(): string;

    /** @param array<string, mixed> $config */
    public function dsn(array $config): string;

    /** @return array<int, mixed> Opciones PDO específicas del motor. */
    public function options(): array;

    /** Ajustes de sesión tras conectar (zona horaria, modo estricto…). */
    public function afterConnect(PDO $pdo): void;

    public function quoteIdentifier(string $identifier): string;

    /** Indica si el motor soporta INSERT ... RETURNING. */
    public function supportsReturning(): bool;

    /** Valor de un instante para un parámetro de consulta (columna de fecha y hora). */
    public function timestamp(DateTimeInterface $at): string;

    /** Texto de la clave $key del objeto JSON de $column (NULL si falta o es null). */
    public function jsonText(string $column, string $key): string;

    /** Condición: el JSON en la ruta $path de $column contiene el JSON del parámetro (un «?»). */
    public function jsonContains(string $column, array $path): string;

    /** Fragmento FROM que une cada elemento (texto) del array JSON $key de $column como {$alias}.v */
    public function jsonArrayElements(string $column, string $key, string $alias): string;

    /** El documento JSON de $column como texto (para búsquedas). */
    public function jsonAsText(string $column): string;

    public function castNumber(string $expression): string;

    public function castInteger(string $expression): string;

    /** Instante de hace N días, con N en un parámetro («?»). */
    public function daysAgo(): string;

    /** Final de un INSERT que ignora el duplicado de una clave única (no otros errores); $conflict[0] se usa en MySQL. */
    public function onConflictIgnore(array $conflict): string;

    /** Final de un INSERT que actualiza $update si ya existe una fila con $conflict. */
    public function onConflictUpdate(array $conflict, array $update): string;

    /** Final de un SELECT que bloquea las filas de la tabla con alias $alias (con JOIN externos). */
    public function forUpdateOf(string $alias): string;

    /** Bloqueo hasta el final de la transacción en curso, por nombre. */
    public function transactionLock(Connection $db, string $name): void;

    public function tableExists(Connection $db, string $table): bool;

    public function isUniqueViolation(PDOException $e): bool;

    /**
     * Búsqueda de texto completo (v3, V3-b, ADR-0056) sobre una columna con texto ya normalizado
     * en PHP (Knowledge\SearchText). PostgreSQL: índice GIN por expresión
     * to_tsvector('simple', columna); MySQL/MariaDB: índice FULLTEXT sobre la columna.
     * Condición con un parámetro ?, que es fullTextQuery().
     */
    public function fullTextMatch(string $column): string;

    /** Puntuación de relevancia del motor (un parámetro ?: fullTextQuery()). Solo sirve para ordenar. */
    public function fullTextRank(string $column): string;

    /**
     * Valor del parámetro: cualquiera de los términos, por prefijo.
     *
     * @param list<string> $terms solo letras y números (SearchText::terms())
     */
    public function fullTextQuery(array $terms): string;

    /**
     * Búsqueda por vectores en SQL (v3, V3-b2, ADR-0056): true si el motor tiene pgvector y el
     * índice HNSW de kb_embeddings (migración 0202). Si no, la similitud se calcula en PHP.
     */
    public function vectorIndex(Connection $db): bool;

    /**
     * Distancia coseno entre la columna de texto «[…]» y un parámetro ? con el mismo formato
     * (solo si vectorIndex()). Para ORDER BY: usa el índice por expresión.
     */
    public function vectorDistance(string $column): string;
}
