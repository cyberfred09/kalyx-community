<?php
declare(strict_types=1);

namespace Kalyx\Core\Database;

use PDO;

defined('KALYX_ENTRY') || exit;

/**
 * Validación común de parámetros de conexión.
 * Impide inyección de DSN (p. ej. "localhost;sslmode=disable") desde el Wizard.
 */
abstract class AbstractDriver implements DriverInterface
{
    public function afterConnect(PDO $pdo): void
    {
    }

    /**
     * @param array<string, mixed> $config
     * @return array{host: string, port: int, database: string}
     */
    protected function validated(array $config, int $defaultPort): array
    {
        $host = (string) ($config['host'] ?? '');
        $database = (string) ($config['database'] ?? '');
        $port = (int) ($config['port'] ?? $defaultPort);

        if (!preg_match('/^[A-Za-z0-9._\-]{1,253}$|^\[[0-9A-Fa-f:]+\]$/', $host)) {
            throw new DatabaseException('Host de base de datos inválido.');
        }
        if (!preg_match('/^[A-Za-z0-9_\-]{1,63}$/', $database)) {
            throw new DatabaseException('Nombre de base de datos inválido.');
        }
        if ($port < 1 || $port > 65535) {
            throw new DatabaseException('Puerto de base de datos inválido.');
        }
        return ['host' => $host, 'port' => $port, 'database' => $database];
    }

    /** Clave JSON incrustable como literal: solo letras, dígitos y _. */
    protected static function key(string $key): string
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $key)) {
            throw new \InvalidArgumentException('Clave JSON no válida.');
        }
        return $key;
    }

    /** @param list<string> $columns */
    protected function columns(array $columns): string
    {
        return implode(', ', array_map($this->quoteIdentifier(...), $columns));
    }
}
