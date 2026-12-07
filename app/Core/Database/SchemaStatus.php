<?php
declare(strict_types=1);

namespace Kalyx\Core\Database;

defined('KALYX_ENTRY') || exit;

/**
 * ¿La base de datos está al día con el código? (ADR-0035)
 *
 * Tras subir una versión nueva puede haber migraciones pendientes hasta SCHEMA_VERSION. Para no
 * consultar la BD en cada petición, cuando se comprueba que está al día se guarda la versión en
 * storage/cache/schema.version: mientras coincida con la del código no se vuelve a mirar.
 */
final class SchemaStatus
{
    private ?bool $current = null;

    public function __construct(
        private readonly MigrationRunner $runner,
        private readonly string $target,
        private readonly string $cacheFile,
    ) {
    }

    public function isCurrent(): bool
    {
        if ($this->current !== null) {
            return $this->current;
        }
        if (is_file($this->cacheFile) && trim((string) @file_get_contents($this->cacheFile)) === $this->target) {
            return $this->current = true;
        }
        $this->current = $this->runner->pending($this->target) === [];
        if ($this->current) {
            $this->remember();
        }
        return $this->current;
    }

    /** @return list<string> versiones pendientes hasta el objetivo */
    public function pending(): array
    {
        return array_keys($this->runner->pending($this->target));
    }

    public function target(): string
    {
        return $this->target;
    }

    /** Olvida lo recordado (tras migrar por consola o al restaurar una copia). */
    public function forget(): void
    {
        $this->current = null;
        @unlink($this->cacheFile);
    }

    private function remember(): void
    {
        $dir = dirname($this->cacheFile);
        if (is_dir($dir) && is_writable($dir)) {
            @file_put_contents($this->cacheFile, $this->target, LOCK_EX);
            @chmod($this->cacheFile, 0660); // el grupo del servidor web puede rehacerlo aunque lo cree la consola
        }
    }
}
