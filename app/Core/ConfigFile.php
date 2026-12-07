<?php
declare(strict_types=1);

namespace Kalyx\Core;

defined('KALYX_ENTRY') || exit;

/**
 * Reescribe un archivo de config/ de forma atómica y con permisos 0600 (como el Wizard). Lo usa
 * la restauración de copias para adoptar la clave de la aplicación de la copia (ADR-0050, B7).
 */
final class ConfigFile
{
    /**
     * Cambia unas claves de config/<name>.php conservando el resto.
     *
     * @param array<string, mixed> $changes
     */
    public static function update(string $root, string $name, array $changes): void
    {
        if (!preg_match('/^[a-z]+$/', $name)) {
            throw new \InvalidArgumentException('Nombre de configuración no válido.');
        }
        $path = $root . '/config/' . $name . '.php';
        $current = is_file($path) ? (static fn (string $f): mixed => require $f)($path) : [];
        $data = array_replace(is_array($current) ? $current : [], $changes);
        $content = "<?php\n/**\n * KALYX CMS - Actualizado el " . date('Y-m-d H:i:s') . ".\n * No subir al repositorio: contiene secretos.\n */\n"
            . "defined('KALYX_ENTRY') || exit;\n\nreturn " . var_export($data, true) . ";\n";
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $old = umask(0077);
        try {
            if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
                throw new \RuntimeException(t('No se pudo escribir config/{nombre}.php: revisa los permisos de config/.', ['nombre' => $name]));
            }
        } finally {
            umask($old);
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException(t('No se pudo escribir config/{nombre}.php: revisa los permisos de config/.', ['nombre' => $name]));
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }
}
