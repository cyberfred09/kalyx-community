<?php
declare(strict_types=1);

namespace Kalyx\Domain\Site;

use Kalyx\Core\I18n\Translator;

defined('KALYX_ENTRY') || exit;

/**
 * Idiomas del contenido del sitio (docs/diseno/sitio-multilingue.md, M2–M3, ADR-0043).
 *
 * - Idioma principal: el del sitio (Locale::site()). Sus páginas tienen pages.locale = '' y
 *   URL sin prefijo (/quienes-somos).
 * - Idiomas adicionales: los elegidos en Ajustes (site.languages), siempre de la lista cerrada
 *   de idiomas instalados (carpetas de lang/). Sus páginas tienen pages.locale = código y URL
 *   con prefijo en minúsculas (/en/about, /pt-br/sobre).
 *
 * Con un solo idioma no hay prefijos ni nada visible: es el caso por defecto.
 */
final class SiteLanguages
{
    public const KEY = 'site.languages';

    public function __construct(
        private readonly Locale $locale,
        private readonly SiteSettings $settings,
        private readonly Translator $base,
    ) {
    }

    /** Código del idioma principal (es, en…). */
    public function primary(): string
    {
        return $this->locale->site()->locale();
    }

    /**
     * Idiomas adicionales activos, en el orden guardado; solo instalados y distintos del principal.
     *
     * @return list<string>
     */
    public function additional(): array
    {
        $saved = $this->settings->get(self::KEY, []);
        $installed = $this->base->locales();
        $primary = $this->primary();
        $out = [];
        foreach (is_array($saved) ? $saved : [] as $code) {
            if (is_string($code) && isset($installed[$code]) && $code !== $primary && !in_array($code, $out, true)) {
                $out[] = $code;
            }
        }
        return $out;
    }

    public function isMultilingual(): bool
    {
        return $this->additional() !== [];
    }

    /**
     * Todos los idiomas del sitio: código de página ('' = principal) => código de idioma.
     *
     * @return array<string, string>
     */
    public function all(): array
    {
        $out = ['' => $this->primary()];
        foreach ($this->additional() as $code) {
            $out[$code] = $code;
        }
        return $out;
    }

    /** Código de idioma real de un valor de pages.locale. */
    public function languageOf(string $pageLocale): string
    {
        return $pageLocale === '' ? $this->primary() : $pageLocale;
    }

    /** Nombre del idioma en su propio idioma («English»). */
    public function name(string $pageLocale): string
    {
        $code = $this->languageOf($pageLocale);
        return $this->base->locales()[$code] ?? $code;
    }

    /** Prefijo de URL de un valor de pages.locale ('' o '/en'). */
    public function prefix(string $pageLocale): string
    {
        return $pageLocale === '' ? '' : '/' . strtolower($pageLocale);
    }

    /** URL relativa de una página: /slug, /en/slug; la portada de cada idioma, / o /en. */
    public function path(string $pageLocale, ?string $slug): string
    {
        $prefix = $this->prefix($pageLocale);
        return $slug === null ? ($prefix === '' ? '/' : $prefix) : $prefix . '/' . $slug;
    }

    /**
     * pages.locale de un prefijo de URL («en», «pt-br»), o null si no es un idioma adicional
     * activo. Nunca se usa el valor recibido: se devuelve el código de la lista.
     */
    public function fromPrefix(string $prefix): ?string
    {
        foreach ($this->additional() as $code) {
            if (strtolower($code) === strtolower($prefix)) {
                return $code;
            }
        }
        return null;
    }

    /**
     * Separa una ruta pública en idioma y slug: '/en/about' → ['en', 'about'], '/about' →
     * ['', 'about'], '/en' → ['en', null], '/' → ['', null].
     *
     * @return array{0: string, 1: string|null}
     */
    public function split(string $path): array
    {
        $parts = explode('/', trim($path, '/'), 2);
        $first = $parts[0];
        if ($first !== '' && ($code = $this->fromPrefix($first)) !== null) {
            return [$code, ($parts[1] ?? '') === '' ? null : $parts[1]];
        }
        return ['', $first === '' ? null : trim($path, '/')];
    }

    /** Traductor de la interfaz para una página de ese idioma (M4). */
    public function translator(string $pageLocale): Translator
    {
        return $pageLocale === '' ? $this->locale->site() : $this->base->withLocale($pageLocale);
    }
}
