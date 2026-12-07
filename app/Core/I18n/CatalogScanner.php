<?php
declare(strict_types=1);

namespace Kalyx\Core\I18n;

defined('KALYX_ENTRY') || exit;

/**
 * Extrae del código los textos traducibles (ADR-0042, T8) y los compara con los catálogos.
 *
 * Reconoce, en PHP y JavaScript:
 *   t('Texto')  $t('Texto')  ->t('Texto', [...])  t("Texto", …, 'contexto')
 *   y la marca de comentario para textos en constantes:  @t  seguida del literal.
 * Solo literales: un texto construido en tiempo de ejecución no se puede extraer (y no debe
 * pasarse a t(); para eso están los marcadores {nombre}).
 */
final class CatalogScanner
{
    private const DIRS = ['app', 'modules', 'installer', 'public/assets/js'];
    private const STRING = '(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")';

    public function __construct(private readonly string $root)
    {
    }

    /**
     * Textos del código, con los archivos donde aparecen.
     *
     * @return array<string, list<string>> clave de catálogo => archivos (relativos)
     */
    public function sources(): array
    {
        $found = [];
        foreach (self::DIRS as $dir) {
            if (!is_dir($this->root . '/' . $dir)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = (string) $file;
                // Ni los catálogos ni el propio motor (sus comentarios llevan ejemplos de uso).
                if (!preg_match('/\.(php|js|mjs)$/', $path) || str_contains($path, '/lang/') || str_contains($path, '/Core/I18n/') || str_ends_with($path, '/i18n.js')) {
                    continue;
                }
                $relative = substr($path, strlen($this->root) + 1);
                foreach (self::extract((string) file_get_contents($path)) as $key) {
                    $found[$key][] = $relative;
                }
            }
        }
        ksort($found);
        return array_map(static fn (array $f): array => array_values(array_unique($f)), $found);
    }

    /** @return list<string> claves de catálogo que aparecen en un fragmento de código */
    public static function extract(string $code): array
    {
        $keys = [];
        // t('…'[, parámetros[, 'contexto']])
        preg_match_all('/(?<![A-Za-z0-9_])t\(\s*' . self::STRING . '\s*(?:,\s*(\[(?:[^\[\]]|\[[^\[\]]*\])*\]|\{[^{}]*\}|null|undefined)\s*(?:,\s*(?:context:\s*)?' . self::STRING . ')?)?/u', $code, $calls, PREG_SET_ORDER);
        foreach ($calls as $m) {
            $keys[] = Translator::key(self::literal($m[1]), isset($m[3]) && $m[3] !== '' ? self::literal($m[3]) : null);
        }
        // Marca para constantes: /* @t */ 'Texto'
        preg_match_all('~/\*\s*@t\s*\*/\s*' . self::STRING . '~u', $code, $marks);
        foreach ($marks[1] as $literal) {
            $keys[] = self::literal($literal);
        }
        return array_values(array_unique($keys));
    }

    /**
     * Estado de un idioma frente al código.
     *
     * @return array{missing: array<string, list<string>>, orphan: list<string>, translated: int, total: int}
     */
    public function report(Translator $translator): array
    {
        $sources = $this->sources();
        $catalog = $translator->catalog();
        $missing = array_diff_key($sources, $catalog);
        return [
            'missing' => $missing,
            'orphan' => array_values(array_diff(array_keys($catalog), array_keys($sources))),
            'translated' => count($sources) - count($missing),
            'total' => count($sources),
        ];
    }

    private static function literal(string $quoted): string
    {
        $body = substr($quoted, 1, -1);
        return $quoted[0] === "'"
            ? str_replace(["\\'", '\\\\'], ["'", '\\'], $body)
            : stripcslashes($body);
    }
}
