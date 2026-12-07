<?php
declare(strict_types=1);

namespace Kalyx\Domain\Site;

use Kalyx\Core\Config;
use Kalyx\Core\Database\Connection;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Security\AuditTrail;

defined('KALYX_ENTRY') || exit;

/**
 * Dirección del sitio (ADR-0046, D1–D4): `site.url` en site_settings, editable en el panel y
 * por consola, con `app.url` de config/app.php como respaldo. Es la única fuente de las URL
 * absolutas (canónicas, hreflang, enlaces de los correos): nunca la cabecera Host, que la
 * controla el cliente. La dirección por la que se entra solo se muestra y se propone (D3).
 */
final class SiteIdentity
{
    public const URL = 'site.url';
    public const FORCE_HTTPS = 'site.force_https';

    public function __construct(
        private readonly SiteSettings $settings,
        private readonly Config $config,
        private readonly Connection $db,
        private readonly AuditTrail $audit,
    ) {
    }

    /** Dirección efectiva sin «/» final, o null si no hay ninguna válida. */
    public function url(): ?string
    {
        return $this->resolve()[0];
    }

    /** @return 'setting'|'config'|'none' de dónde sale la dirección efectiva */
    public function source(): string
    {
        return $this->resolve()[1];
    }

    /** @return array{0: string|null, 1: 'setting'|'config'|'none'} */
    private function resolve(): array
    {
        $stored = $this->settings->get(self::URL);
        if (is_string($stored) && ($url = self::normalize($stored)) !== null) {
            return [$url, 'setting'];
        }
        $fallback = self::normalize((string) $this->config->get('app.url', ''));
        return $fallback !== null ? [$fallback, 'config'] : [null, 'none'];
    }

    /** URL absoluta de una ruta interna («/contacto»), o null sin dirección configurada. */
    public function absolute(string $path): ?string
    {
        $base = $this->url();
        return $base === null ? null : $base . '/' . ltrim($path, '/');
    }

    /**
     * Valida y normaliza una dirección (D2): http(s), nombre o IP, puerto opcional, ruta
     * opcional; sin usuario, consulta ni fragmento. Devuelve null si no es válida.
     */
    public static function normalize(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 255 || preg_match('/[\s\x00-\x1f\x7f\\\\]/', $url)) {
            return null;
        }
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['scheme'], $p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
            || str_contains($url, '?') || str_contains($url, '#')) {
            return null;
        }
        $scheme = strtolower($p['scheme']);
        $host = strtolower($p['host']);
        if (!in_array($scheme, ['http', 'https'], true) || !self::validHost($host)) {
            return null;
        }
        $port = $p['port'] ?? null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }
        $path = rtrim($p['path'] ?? '', '/');
        if ($path !== '' && !preg_match('#^(/[A-Za-z0-9._~-]+)+$#', $path)) {
            return null;
        }
        $default = $scheme === 'https' ? 443 : 80;
        return $scheme . '://' . $host . ($port !== null && $port !== $default ? ':' . $port : '') . $path;
    }

    private static function validHost(string $host): bool
    {
        if (str_starts_with($host, '[')) {
            return str_ends_with($host, ']') && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }
        return strlen($host) <= 253
            && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host) === 1;
    }

    /**
     * Dirección por la que llega la petición (esquema, Host y carpeta de la instalación), o null
     * si la cabecera Host no es válida. **No es de fiar:** solo para mostrarla y proponerla (D3).
     */
    public static function observed(Request $request): ?string
    {
        $host = (string) $request->header('host');
        // Solo nombre o IP y puerto: nada de rutas, usuarios ni consultas colados en la cabecera.
        if (!preg_match('/^(?:\[[0-9a-f:.]+\]|[a-z0-9.-]+)(?::\d{1,5})?$/i', $host)) {
            return null;
        }
        return self::normalize(($request->isSecure() ? 'https' : 'http') . '://' . $host . $request->basePath());
    }

    /** ¿Se entra por la dirección configurada? Sin dirección configurada no hay nada que comparar. */
    public function matches(Request $request): bool
    {
        $url = $this->url();
        return $url === null || self::observed($request) === $url;
    }

    /** «Forzar HTTPS» activo (D5): solo cuenta con una dirección https://. */
    public function forceHttps(): bool
    {
        return $this->settings->get(self::FORCE_HTTPS) === true && str_starts_with((string) $this->url(), 'https://');
    }

    /**
     * ¿Se puede activar «Forzar HTTPS» desde esta petición? (D5) Solo si la dirección es https://
     * y se está entrando ya por ella: así está probado que el certificado funciona y nadie se
     * queda fuera del panel.
     */
    public function canForceHttps(Request $request): bool
    {
        $url = $this->url();
        return $url !== null && str_starts_with($url, 'https://') && $request->isSecure() && self::observed($request) === $url;
    }

    /**
     * Activa o desactiva «Forzar HTTPS». Desde el panel hay que pasar la petición para comprobar
     * canForceHttps(); desde la consola (null) solo se exige una dirección https://.
     *
     * @throws \InvalidArgumentException si no se puede activar
     */
    public function setForceHttps(?int $actorId, bool $on, ?Request $request, string $origin, string $ip, string $ua): void
    {
        if ($on && !str_starts_with((string) $this->url(), 'https://')) {
            throw new \InvalidArgumentException(t('Para forzar HTTPS, la dirección del sitio tiene que empezar por https://.'));
        }
        if ($on && $request !== null && !$this->canForceHttps($request)) {
            throw new \InvalidArgumentException(t('Para activarlo, entra al panel por la dirección del sitio con https:// ({url}): así se comprueba que el certificado funciona.', ['url' => (string) $this->url()]));
        }
        if (($this->settings->get(self::FORCE_HTTPS) === true) === $on) {
            return;
        }
        $this->db->transaction(function () use ($actorId, $on, $origin, $ip, $ua): void {
            $this->settings->set(self::FORCE_HTTPS, $on, $actorId);
            $this->audit->record($actorId, $on ? 'site.https_forced' : 'site.https_unforced', 'setting', self::FORCE_HTTPS, ['origin' => $origin], $ip, $ua);
        });
    }

    /**
     * Cambia la dirección (D2, D6) y devuelve los contenidos que aún enlazan a la anterior (D4).
     *
     * @return array{old: string|null, new: string, references: list<array{type: string, id: int, name: string}>}
     * @throws \InvalidArgumentException si la dirección no es válida
     */
    public function change(?int $actorId, string $url, string $origin, string $ip, string $ua): array
    {
        $new = self::normalize($url);
        if ($new === null) {
            throw new \InvalidArgumentException(t('La dirección no es válida: usa http:// o https://, un nombre o IP, y la carpeta si la hay (sin ? ni #).'));
        }
        $old = $this->url();
        if ($new !== $old || $this->source() !== 'setting') {
            $this->db->transaction(function () use ($actorId, $old, $new, $origin, $ip, $ua): void {
                $this->settings->set(self::URL, $new, $actorId);
                $this->audit->record($actorId, 'site.url_changed', 'setting', self::URL, ['url' => [$old, $new], 'origin' => $origin], $ip, $ua);
                // Con una dirección http:// no se puede forzar HTTPS (D5): se desactiva sola.
                if (!str_starts_with($new, 'https://') && $this->settings->get(self::FORCE_HTTPS) === true) {
                    $this->settings->set(self::FORCE_HTTPS, false, $actorId);
                    $this->audit->record($actorId, 'site.https_unforced', 'setting', self::FORCE_HTTPS, ['reason' => 'http_address', 'origin' => $origin], $ip, $ua);
                }
            });
        }
        return ['old' => $old, 'new' => $new, 'references' => $old !== null && $old !== $new ? $this->references($old) : []];
    }

    /**
     * Páginas, partes y menús cuyo contenido contiene la dirección (sin el esquema, para cazar
     * también la otra variante http/https). Solo se listan, no se reemplaza nada (D4).
     *
     * @return list<array{type: string, id: int, name: string}>
     */
    public function references(string $url): array
    {
        $needle = '%' . strtr((string) preg_replace('~^https?:~', '', $url), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $d = $this->db->driver();
        $out = [];
        $queries = [
            'page' => 'SELECT id, title AS name FROM pages WHERE ' . $d->jsonAsText('layout_structure') . " LIKE ? ESCAPE '!' OR " . $d->jsonAsText('meta_seo') . " LIKE ? ESCAPE '!' ORDER BY id",
            'part' => 'SELECT id, name FROM layout_parts WHERE ' . $d->jsonAsText('structure') . " LIKE ? ESCAPE '!' ORDER BY id",
            'menu' => 'SELECT id, name FROM navigation_menus WHERE ' . $d->jsonAsText('items') . " LIKE ? ESCAPE '!' ORDER BY id",
        ];
        foreach ($queries as $type => $sql) {
            $params = array_fill(0, substr_count($sql, '?'), $needle);
            foreach ($this->db->select($sql, $params) as $row) {
                $out[] = ['type' => $type, 'id' => (int) $row['id'], 'name' => (string) $row['name']];
            }
        }
        return $out;
    }
}
