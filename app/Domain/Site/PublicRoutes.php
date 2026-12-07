<?php
declare(strict_types=1);

namespace Kalyx\Domain\Site;

use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Page\PageException;
use Kalyx\Domain\Page\Slug;

defined('KALYX_ENTRY') || exit;

/**
 * Nombres de las rutas públicas del comercio, traducidos por idioma (v2, comercio C8b, Q8).
 *
 * Cada ruta tiene una clave fija (account, login…) y un slug por idioma del sitio:
 *   1. el elegido en Ajustes (`shop.routes` = {locale: {clave: slug}}), si lo hay;
 *   2. si no, la traducción del nombre por defecto en el catálogo de ese idioma (contexto «ruta»):
 *      «cuenta» en español, «account» en inglés…;
 *   3. si la traducción no es un slug válido, el nombre por defecto.
 * Los de primer nivel (TOP) quedan reservados frente a los slugs de página de ese idioma mientras
 * su función está activa. Al cambiar uno, el anterior se guarda en `shop.routes_history` y
 * redirige con 301.
 */
final class PublicRoutes
{
    public const SETTING = 'shop.routes';
    public const HISTORY = 'shop.routes_history';

    /** clave => nombre por defecto (texto fuente de la traducción, contexto «ruta»). */
    public const DEFAULTS = [
        'shop' => 'tienda',
        'category' => 'categoria',
        'cart' => 'carrito',
        'checkout' => 'pedido',
        'memberships' => 'membresias',
        'account' => 'cuenta',
        'login' => 'entrar',
        'register' => 'registro',
        'recover' => 'recuperar',
        'verify' => 'verificar',
        'logout' => 'salir',
        'addresses' => 'direcciones',
        'orders' => 'pedidos',
        'tickets' => 'tickets',
        'assistant' => 'asistente',
        // Entradas y noticias (v5, V5-b): /blog, /noticias y sus subrutas de categoría y etiqueta.
        'blog' => 'blog',
        'news' => 'noticias',
        'tag' => 'etiqueta',
    ];

    /** Rutas de primer nivel (las que compiten con los slugs de página). */
    public const TOP = ['shop', 'cart', 'checkout', 'memberships', 'account', 'blog', 'news'];

    /** @var array<string, array<string, string>> caché por idioma */
    private array $cache = [];

    /** @param \Closure(): list<string> $activeKeys claves cuya función está activa (las demás no se reservan) */
    public function __construct(
        private readonly SiteSettings $settings,
        private readonly SiteLanguages $languages,
        private readonly AuditTrail $audit,
        private readonly \Closure $activeKeys,
    ) {
    }

    /** Slug de una ruta en un idioma de página ('' = principal). */
    public function slug(string $key, string $pageLocale = ''): string
    {
        return $this->all($pageLocale)[$key] ?? throw new \InvalidArgumentException('Ruta pública desconocida: ' . $key);
    }

    /** @return array<string, string> clave => slug en ese idioma */
    public function all(string $pageLocale = ''): array
    {
        if (isset($this->cache[$pageLocale])) {
            return $this->cache[$pageLocale];
        }
        $custom = $this->custom()[$pageLocale] ?? [];
        $tr = $this->languages->translator($pageLocale);
        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $slug = $custom[$key] ?? Slug::fromTitle(self::translated($tr, $key));
            $out[$key] = self::valid($slug) ? $slug : $default;
        }
        return $this->cache[$pageLocale] = $out;
    }

    /** @return array<string, string> nombres propios de un idioma (clave => slug); lo demás, por defecto */
    public function customFor(string $pageLocale): array
    {
        return $this->custom()[$pageLocale] ?? [];
    }

    /** @return list<string> nombres anteriores de primer nivel de un idioma (los que redirigen) */
    public function oldNames(string $pageLocale): array
    {
        $current = $this->all($pageLocale);
        return array_values(array_filter(array_keys($this->history()[$pageLocale] ?? []), fn (string $old): bool
            => in_array($this->history()[$pageLocale][$old], self::TOP, true) && !in_array($old, $current, true) && self::valid($old)));
    }

    /** Nombre por defecto (traducción del catálogo) de una ruta en un idioma. */
    public function defaultFor(string $key, string $pageLocale): string
    {
        $slug = Slug::fromTitle(self::translated($this->languages->translator($pageLocale), $key));
        return self::valid($slug) ? $slug : (self::DEFAULTS[$key] ?? $key);
    }

    /**
     * Ruta relativa: path('account', 'en') → /en/account; path('account', '', 'login') →
     * /cuenta/entrar. Los parámetros extra se añaden tal cual (ya son slugs).
     */
    public function path(string $key, string $pageLocale = '', string ...$sub): string
    {
        $parts = [$this->slug($key, $pageLocale)];
        foreach ($sub as $s) {
            $parts[] = isset(self::DEFAULTS[$s]) ? $this->slug($s, $pageLocale) : $s;
        }
        $prefix = $this->languages->prefix($pageLocale);
        return $prefix . '/' . implode('/', $parts);
    }

    /**
     * Slugs de primer nivel reservados en un idioma (solo los de las funciones activas).
     *
     * @return list<string>
     */
    public function reserved(string $pageLocale = ''): array
    {
        $all = $this->all($pageLocale);
        $active = ($this->activeKeys)();
        return array_values(array_map(static fn (string $k): string => $all[$k], array_filter(self::TOP, static fn (string $k): bool => in_array($k, $active, true))));
    }

    /**
     * ¿El primer segmento de una ruta es un nombre anterior? Devuelve la ruta nueva para el 301.
     * '/en/acount/login' con «acount» como nombre antiguo de account en inglés → '/en/account/login'.
     */
    public function redirectFor(string $path): ?string
    {
        [$locale, $rest] = $this->languages->split($path);
        if ($rest === null) {
            return null;
        }
        $segments = explode('/', $rest);
        $history = $this->history()[$locale] ?? [];
        $key = $history[$segments[0]] ?? null;
        if ($key === null || !isset(self::DEFAULTS[$key]) || $this->slug($key, $locale) === $segments[0]) {
            return null;
        }
        $segments[0] = $this->slug($key, $locale);
        return $this->languages->prefix($locale) . '/' . implode('/', $segments);
    }

    /**
     * Guarda los nombres de un idioma. Vacío = el de la traducción. Comprueba que sean slugs, que no
     * se repitan, que no choquen con las rutas del sistema ni con $pageSlugs (slugs de página de
     * ese idioma). El nombre anterior queda en el historial para el 301.
     *
     * @param array<string, string> $in clave => slug
     * @param list<string> $pageSlugs
     * @return list<string> claves cambiadas
     * @throws PageException
     */
    public function save(?int $actorId, string $pageLocale, array $in, array $pageSlugs, string $ip, string $ua): array
    {
        $before = $this->all($pageLocale);
        $custom = $this->custom();
        $errors = [];
        $mine = [];
        foreach (self::DEFAULTS as $key => $_) {
            $v = strtolower(trim((string) ($in[$key] ?? '')));
            if ($v === '') {
                continue;
            }
            if (!self::valid($v)) {
                $errors[] = t('«{slug}» no es un nombre de ruta válido: minúsculas sin acentos, números y guiones.', ['slug' => $v]);
                continue;
            }
            $mine[$key] = $v;
        }
        $custom[$pageLocale] = $mine;
        $custom = array_filter($custom);
        $this->cache = [];
        $saved = $this->settings->get(self::SETTING);
        $this->overrideCustom($custom);
        $after = $this->all($pageLocale);
        // Ningún nombre se repite (tampoco entre las subrutas de la cuenta: chocarían entre sí).
        if (count(array_unique($after)) !== count($after)) {
            $errors[] = t('Dos rutas no pueden tener el mismo nombre.');
        }
        // Los de primer nivel tampoco pueden ser rutas del sistema, códigos de idioma ni páginas.
        foreach (self::TOP as $k) {
            $slug = $after[$k];
            if (Slug::problem($slug) !== null || in_array($slug, $pageSlugs, true)) {
                $errors[] = t('El nombre «{slug}» ya lo usa una página o el sistema.', ['slug' => $slug]);
            }
        }
        $this->overrideCustom(null);
        $this->cache = [];
        if ($errors !== []) {
            throw new PageException(array_values(array_unique($errors)));
        }
        $changed = array_keys(array_diff_assoc($after, $before));
        if ($changed === [] && self::clean($saved) === array_filter($custom)) {
            return [];
        }
        $history = $this->history();
        foreach ($changed as $key) {
            $history[$pageLocale][$before[$key]] = $key;
            unset($history[$pageLocale][$after[$key]]);
        }
        $this->settings->set(self::SETTING, $custom, $actorId);
        $this->settings->set(self::HISTORY, $history, $actorId);
        if ($changed !== []) {
            $this->audit->record($actorId, 'settings.updated', 'setting', self::SETTING, ['locale' => $pageLocale, 'routes' => array_map(
                static fn (string $k): array => [$before[$k], $after[$k]], array_combine($changed, $changed)
            )], $ip, $ua);
        }
        $this->cache = [];
        return $changed;
    }

    /**
     * Nombre por defecto en el idioma del traductor. Llamadas explícitas (y no t($variable)) para
     * que el extractor de traducciones encuentre los textos, con el contexto «ruta».
     */
    private static function translated(\Kalyx\Core\I18n\Translator $tr, string $key): string
    {
        return match ($key) {
            'shop' => $tr->t('tienda', [], 'ruta'),
            'category' => $tr->t('categoria', [], 'ruta'),
            'cart' => $tr->t('carrito', [], 'ruta'),
            'checkout' => $tr->t('pedido', [], 'ruta'),
            'memberships' => $tr->t('membresias', [], 'ruta'),
            'account' => $tr->t('cuenta', [], 'ruta'),
            'login' => $tr->t('entrar', [], 'ruta'),
            'register' => $tr->t('registro', [], 'ruta'),
            'recover' => $tr->t('recuperar', [], 'ruta'),
            'verify' => $tr->t('verificar', [], 'ruta'),
            'logout' => $tr->t('salir', [], 'ruta'),
            'addresses' => $tr->t('direcciones', [], 'ruta'),
            'orders' => $tr->t('pedidos', [], 'ruta'),
            'tickets' => $tr->t('tickets', [], 'ruta'),
            'assistant' => $tr->t('asistente', [], 'ruta'),
            'blog' => $tr->t('blog', [], 'ruta'),
            'news' => $tr->t('noticias', [], 'ruta'),
            'tag' => $tr->t('etiqueta', [], 'ruta'),
            default => self::DEFAULTS[$key] ?? $key,
        };
    }

    public static function valid(string $slug): bool
    {
        return $slug !== '' && strlen($slug) <= 60 && (bool) preg_match(Slug::PATTERN, $slug);
    }

    /** @var array<string, array<string, string>>|null valores en prueba durante save() */
    private ?array $pending = null;

    private function overrideCustom(?array $custom): void
    {
        $this->pending = $custom;
    }

    /** @return array<string, array<string, string>> */
    private function custom(): array
    {
        if ($this->pending !== null) {
            return $this->pending;
        }
        return self::clean($this->settings->get(self::SETTING));
    }

    /** @return array<string, array<string, string>> */
    private function history(): array
    {
        return self::clean($this->settings->get(self::HISTORY));
    }

    /** @return array<string, array<string, string>> */
    private static function clean(mixed $v): array
    {
        $out = [];
        foreach (is_array($v) ? $v : [] as $locale => $map) {
            if (!is_string($locale) || !is_array($map)) {
                continue;
            }
            foreach ($map as $k => $s) {
                if (is_string($k) && is_string($s)) {
                    $out[$locale][$k] = $s;
                }
            }
        }
        return $out;
    }
}
