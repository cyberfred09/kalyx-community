<?php
declare(strict_types=1);

namespace Kalyx\Core\I18n;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

defined('KALYX_ENTRY') || exit;

/**
 * Traducción de la interfaz (ADR-0042, docs/diseno/internacionalizacion.md).
 *
 * - El español es el idioma de origen: el propio texto es la clave. t('Guardar') devuelve
 *   «Guardar» en español sin buscar nada y su traducción en los demás idiomas; si falta, sale
 *   el español (nunca una clave).
 * - Catálogos: lang/<idioma>/*.php y modules/<Módulo>/lang/<idioma>/*.php, cada uno devuelve
 *   un array texto => traducción. lang/<idioma>/_meta.php describe el idioma (nombre, formatos
 *   de fecha y regla de plural). Añadir un idioma es añadir su carpeta.
 * - Marcadores {nombre} y plurales «{n, plural, one {…} other {…}}». El resultado es texto
 *   plano: se escapa al pintarlo, como cualquier otro dato.
 * - El idioma se elige de la lista cerrada de carpetas existentes; nunca se construye una ruta
 *   con un valor recibido.
 */
final class Translator
{
    public const SOURCE = 'es';
    private const SOURCE_META = ['name' => 'Español', 'date' => 'd/m/Y', 'datetime' => 'd/m/Y H:i', 'short' => 'd/m H:i', 'full' => 'd/m/Y H:i:s'];
    private const CONTEXT = "\x04";
    /** Marcas del modo de depuración (T8) para los textos sin traducción. */
    public const DEBUG_OPEN = '⟦';
    public const DEBUG_CLOSE = '⟧';

    /** Modo de depuración (config app.i18n_debug): marca en pantalla lo que no tiene traducción. */
    private static bool $debug = false;

    /** Traductor de la petición en curso (o una función que lo resuelve la primera vez que hace falta). */
    private static self|\Closure|null $current = null;

    /** @var array<string, string>|null */
    private ?array $catalog = null;
    /** @var array<string, mixed>|null */
    private ?array $meta = null;

    public function __construct(
        private readonly string $root,
        private readonly string $locale = self::SOURCE,
    ) {
    }

    /**
     * Fija el traductor de la petición en curso: lo usa la función global t(). Admite una
     * función para resolverlo solo si llega a hacer falta (el idioma del sitio lee la BD).
     */
    public static function use(self|\Closure|null $translator): void
    {
        self::$current = $translator;
    }

    /**
     * Activa el modo de depuración de la traducción: en un idioma distinto del de origen, los
     * textos de t() sin traducción salen entre ⟦ ⟧. Lo que siga en español sin marcas es texto
     * fijo en el código (fuera de t()). Solo para desarrollo: lo fija config app.i18n_debug.
     */
    public static function debug(bool $on): void
    {
        self::$debug = $on;
    }

    public static function isDebug(): bool
    {
        return self::$debug;
    }

    public static function current(): self
    {
        if (self::$current instanceof \Closure) {
            $resolver = self::$current;
            self::$current = null; // si el resolvedor falla o traduce algo, no se entra en bucle
            try {
                $resolved = $resolver();
            } catch (\Throwable) {
                $resolved = null; // p. ej. la BD caída: los mensajes salen en el idioma de origen
            }
            self::$current = $resolved instanceof self ? $resolved : null;
        }
        return self::$current ??= new self(defined('KALYX_ROOT') ? KALYX_ROOT : dirname(__DIR__, 3));
    }

    public function locale(): string
    {
        return $this->locale;
    }

    /** Mismo traductor en otro idioma (si no existe, el de origen). */
    public function withLocale(?string $locale): self
    {
        $locale = $locale !== null && isset($this->locales()[$locale]) ? $locale : self::SOURCE;
        return $locale === $this->locale ? $this : new self($this->root, $locale);
    }

    /**
     * Idiomas disponibles: el de origen y cada carpeta de lang/ con su _meta.php.
     *
     * @return array<string, string> código => nombre en su propio idioma
     */
    public function locales(): array
    {
        $out = [self::SOURCE => self::SOURCE_META['name']];
        foreach (glob($this->root . '/lang/*/_meta.php') ?: [] as $file) {
            $code = basename(dirname($file));
            if ($code !== self::SOURCE && preg_match('/^[a-z]{2}(?:-[A-Z]{2})?$/', $code)) {
                $meta = self::load($file);
                $out[$code] = is_string($meta['name'] ?? null) ? $meta['name'] : $code;
            }
        }
        return $out;
    }

    /**
     * El idioma disponible que mejor encaja con la cabecera Accept-Language (o el de origen), en
     * el orden del navegador: el código exacto (pt-BR), luego el idioma base (pt) y luego
     * cualquier variante disponible de ese idioma (pt → pt-BR). Solo devuelve códigos de la
     * lista cerrada de locales().
     */
    public function preferred(string $acceptLanguage): string
    {
        $available = $this->locales();
        $byLower = array_combine(array_map('strtolower', array_keys($available)), array_keys($available));
        foreach (explode(',', $acceptLanguage) as $part) {
            $tag = strtolower(str_replace('_', '-', trim(explode(';', $part)[0])));
            $base = substr($tag, 0, 2);
            if (isset($byLower[$tag])) {
                return $byLower[$tag];
            }
            if (isset($byLower[$base])) {
                return $byLower[$base];
            }
            foreach ($byLower as $lower => $code) {
                if ($base !== '' && str_starts_with($lower, $base . '-')) {
                    return $code;
                }
            }
        }
        return self::SOURCE;
    }

    /**
     * @param array<string, scalar|\Stringable|null> $params valores de los marcadores {nombre}
     * @param string|null $context distingue textos iguales con significado distinto
     */
    public function t(string $text, array $params = [], ?string $context = null): string
    {
        $out = $text;
        if ($this->locale !== self::SOURCE) {
            $catalog = $this->catalog ??= $this->catalog();
            $found = $catalog[$context !== null ? $context . self::CONTEXT . $text : $text] ?? null;
            if ($found === null && self::$debug) {
                return self::DEBUG_OPEN . ($params === [] && !str_contains($text, '{') ? $text : $this->format($text, $params)) . self::DEBUG_CLOSE;
            }
            $out = $found ?? $text;
        }
        return $params === [] && !str_contains($out, '{') ? $out : $this->format($out, $params);
    }

    /** Fecha u hora según el idioma. $format: date | datetime | short. */
    public function date(DateTimeInterface|string|null $value, string $format = 'datetime', ?DateTimeZone $zone = null): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $date = $value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : new DateTimeImmutable($value);
        $pattern = $this->meta()[$format] ?? self::SOURCE_META[$format] ?? self::SOURCE_META['datetime'];
        return $date->setTimezone($zone ?? new DateTimeZone(date_default_timezone_get()))->format((string) $pattern);
    }

    /**
     * Catálogo para los scripts de una pantalla (T-c): solo las traducciones de los textos que
     * aparecen en esos archivos (rutas relativas a la raíz, admite comodines), para el
     * <script type="application/json" id="k-i18n">. En español no lleva mensajes.
     *
     * @param list<string> $files p. ej. ['public/assets/js/editor/*.js']
     * @return array{locale: string, plural: string, messages: array<string, string>, debug?: true}
     */
    public function scriptCatalog(array $files): array
    {
        $messages = [];
        if ($this->locale !== self::SOURCE) {
            $catalog = $this->catalog ??= $this->catalog();
            foreach ($files as $pattern) {
                foreach (glob($this->root . '/' . ltrim($pattern, '/')) ?: [] as $file) {
                    foreach (CatalogScanner::extract((string) file_get_contents($file)) as $key) {
                        if (isset($catalog[$key]) && $catalog[$key] !== '') {
                            $messages[$key] = $catalog[$key];
                        }
                    }
                }
            }
            ksort($messages);
        }
        $out = ['locale' => $this->locale, 'plural' => (string) ($this->meta()['plural'] ?? 'n=1'), 'messages' => $messages];
        if (self::$debug && $this->locale !== self::SOURCE) {
            $out['debug'] = true;
        }
        return $out;
    }

    /** Catálogo completo del idioma (para lang:scan y los tests). @return array<string, string> */
    public function catalog(): array
    {
        if ($this->locale === self::SOURCE) {
            return [];
        }
        $catalog = [];
        $files = array_merge(
            glob($this->root . '/lang/' . $this->locale . '/*.php') ?: [],
            glob($this->root . '/modules/*/lang/' . $this->locale . '/*.php') ?: []
        );
        foreach ($files as $file) {
            if (basename($file) === '_meta.php') {
                continue;
            }
            foreach (self::load($file) as $source => $translation) {
                if (is_string($source) && is_string($translation) && $translation !== '') {
                    $catalog[$source] = $translation;
                }
            }
        }
        return $catalog;
    }

    /** Clave de catálogo de un texto con contexto. */
    public static function key(string $text, ?string $context = null): string
    {
        return $context !== null ? $context . self::CONTEXT . $text : $text;
    }

    /** @param array<string, mixed> $params */
    private function format(string $text, array $params): string
    {
        // Plurales: {n, plural, one {1 página} other {{n} páginas}}
        $text = (string) preg_replace_callback(
            '/\{(\w+), plural, one \{((?:[^{}]|\{\w+\})*)\} other \{((?:[^{}]|\{\w+\})*)\}\}/u',
            fn (array $m): string => $this->isOne($params[$m[1]] ?? 0) ? $m[2] : $m[3],
            $text
        );
        return (string) preg_replace_callback(
            '/\{(\w+)\}/',
            static fn (array $m): string => array_key_exists($m[1], $params) ? (string) $params[$m[1]] : $m[0],
            $text
        );
    }

    /** Regla de plural del idioma: «one» si n = 1 (o n < 2, p. ej. en francés). */
    private function isOne(mixed $n): bool
    {
        $n = is_numeric($n) ? $n + 0 : 0;
        return ($this->meta()['plural'] ?? 'n=1') === 'n<2' ? $n < 2 : $n == 1;
    }

    /** @return array<string, mixed> */
    private function meta(): array
    {
        if ($this->meta === null) {
            $file = $this->root . '/lang/' . $this->locale . '/_meta.php';
            $this->meta = $this->locale !== self::SOURCE && is_file($file) ? self::load($file) + self::SOURCE_META : self::SOURCE_META;
        }
        return $this->meta;
    }

    /** @return array<mixed> */
    private static function load(string $file): array
    {
        $data = (static fn (string $f): mixed => require $f)($file);
        return is_array($data) ? $data : [];
    }
}
