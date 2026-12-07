<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Contenido incrustado con lista cerrada de proveedores (ADR-0028). Quien edita pega la
 * dirección normal del contenido; aquí se reconoce el proveedor, se extrae SOLO el
 * identificador o las coordenadas y se construye la URL de incrustado. Nunca se acepta
 * código <iframe> ni una URL de incrustado arbitraria.
 */
final class Embed
{
    /** Proveedor => [nombre visible, origen (frame-src), sandbox, allow, carga al hacer clic por defecto] */
    public const PROVIDERS = [
        'youtube' => ['YouTube', 'https://www.youtube-nocookie.com', 'allow-scripts allow-same-origin allow-presentation allow-popups allow-popups-to-escape-sandbox',
            'accelerometer; encrypted-media; gyroscope; picture-in-picture; fullscreen', true],
        'vimeo' => ['Vimeo', 'https://player.vimeo.com', 'allow-scripts allow-same-origin allow-presentation allow-popups',
            'fullscreen; picture-in-picture', false],
        'osm' => ['OpenStreetMap', 'https://www.openstreetmap.org', 'allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox', '', false],
        'gmaps' => ['Google Maps', 'https://www.google.com', 'allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox', 'fullscreen', true],
    ];

    /**
     * @return array{provider: string, src: string, link: string, label: string}|null
     *   src: URL de incrustado construida aquí · link: dirección pública para abrir fuera
     */
    public static function parse(string $url): ?array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\s<>"\'\\\\]/', $url)) {
            return null;
        }
        if (!preg_match('~^https?://~i', $url)) {
            $url = 'https://' . $url;
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $host = strtolower($parts['host']);
        $path = $parts['path'] ?? '/';
        parse_str($parts['query'] ?? '', $query);
        $fragment = $parts['fragment'] ?? '';

        return self::youtube($host, $path, $query)
            ?? self::vimeo($host, $path, $query)
            ?? self::osm($host, $path, $query, $fragment)
            ?? self::gmaps($host, $path, $query);
    }

    /** @param array<string, mixed> $q */
    private static function youtube(string $host, string $path, array $q): ?array
    {
        $id = null;
        if (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com'], true)) {
            if ($path === '/watch' && is_string($q['v'] ?? null)) {
                $id = $q['v'];
            } elseif (preg_match('~^/(?:embed|shorts|live|v)/([^/]+)~', $path, $m)) {
                $id = $m[1];
            }
        } elseif ($host === 'youtu.be' && preg_match('~^/([^/]+)~', $path, $m)) {
            $id = $m[1];
        }
        if ($id === null || !preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) {
            return null;
        }
        $start = self::seconds((string) ($q['t'] ?? $q['start'] ?? ''));
        return [
            'provider' => 'youtube',
            'src' => "https://www.youtube-nocookie.com/embed/{$id}?rel=0" . ($start > 0 ? "&start={$start}" : ''),
            'link' => "https://www.youtube.com/watch?v={$id}" . ($start > 0 ? "&t={$start}s" : ''),
            'label' => 'YouTube',
        ];
    }

    /** @param array<string, mixed> $q */
    private static function vimeo(string $host, string $path, array $q): ?array
    {
        if (in_array($host, ['vimeo.com', 'www.vimeo.com'], true) && preg_match('~^/(?:channels/[A-Za-z0-9_-]+/|video/)?(\d{1,12})(?:/([a-f0-9]{6,20}))?/?$~', $path, $m)) {
            [$id, $hash] = [$m[1], $m[2] ?? null];
        } elseif ($host === 'player.vimeo.com' && preg_match('~^/video/(\d{1,12})/?$~', $path, $m)) {
            [$id, $hash] = [$m[1], is_string($q['h'] ?? null) && preg_match('/^[a-f0-9]{6,20}$/', $q['h']) ? $q['h'] : null];
        } else {
            return null;
        }
        return [
            'provider' => 'vimeo',
            'src' => "https://player.vimeo.com/video/{$id}?dnt=1" . ($hash ? "&h={$hash}" : ''),
            'link' => "https://vimeo.com/{$id}" . ($hash ? "/{$hash}" : ''),
            'label' => 'Vimeo',
        ];
    }

    /** @param array<string, mixed> $q */
    private static function osm(string $host, string $path, array $q, string $fragment): ?array
    {
        if (!in_array($host, ['openstreetmap.org', 'www.openstreetmap.org', 'osm.org'], true)) {
            return null;
        }
        $lat = $lon = null;
        $zoom = 15;
        if (preg_match('~(?:^|&)map=(\d{1,2})/(-?\d{1,2}(?:\.\d+)?)/(-?\d{1,3}(?:\.\d+)?)~', $fragment, $m)) {
            [$zoom, $lat, $lon] = [(int) $m[1], (float) $m[2], (float) $m[3]];
        }
        $marker = isset($q['mlat'], $q['mlon']) && is_numeric($q['mlat']) && is_numeric($q['mlon']);
        if ($marker) {
            [$lat, $lon] = [(float) $q['mlat'], (float) $q['mlon']];
        }
        if ($lat === null || $lon === null) {
            return null;
        }
        return self::osmEmbed($lat, $lon, $zoom, true);
    }

    /** Mapa de OpenStreetMap centrado en unas coordenadas (también lo usa el widget mapa, M10). */
    public static function osmEmbed(float $lat, float $lon, int $zoom, bool $marker): ?array
    {
        if ($lat < -85 || $lat > 85 || $lon < -180 || $lon > 180) {
            return null;
        }
        $zoom = max(1, min(19, $zoom));
        // Caja aproximada para ese zoom (el visor ajusta al tamaño del marco).
        $dLon = 360 / (2 ** $zoom) * 1.2;
        $dLat = $dLon * 0.6;
        $f = static fn (float $v): string => rtrim(rtrim(sprintf('%.6F', $v), '0'), '.');
        $bbox = implode(',', [$f(max(-180, $lon - $dLon)), $f(max(-85, $lat - $dLat)), $f(min(180, $lon + $dLon)), $f(min(85, $lat + $dLat))]);
        return [
            'provider' => 'osm',
            'src' => 'https://www.openstreetmap.org/export/embed.html?bbox=' . $bbox . '&layer=mapnik' . ($marker ? '&marker=' . $f($lat) . ',' . $f($lon) : ''),
            'link' => 'https://www.openstreetmap.org/?mlat=' . $f($lat) . '&mlon=' . $f($lon) . '#map=' . $zoom . '/' . $f($lat) . '/' . $f($lon),
            'label' => 'OpenStreetMap',
        ];
    }

    /** @param array<string, mixed> $q */
    private static function gmaps(string $host, string $path, array $q): ?array
    {
        if (!in_array($host, ['google.com', 'www.google.com', 'maps.google.com', 'google.es', 'www.google.es'], true) || !str_starts_with($path, '/maps')) {
            return null;
        }
        $query = null;
        $zoom = 15;
        if (preg_match('~@(-?\d{1,2}\.\d+),(-?\d{1,3}\.\d+),(\d{1,2}(?:\.\d+)?)z~', $path, $m)) {
            $query = $m[1] . ',' . $m[2];
            $zoom = (int) $m[3];
        }
        if (preg_match('~^/maps/place/([^/@]+)~', $path, $m)) {
            $query = urldecode(str_replace('+', ' ', $m[1]));
        } elseif (is_string($q['q'] ?? null)) {
            $query = $q['q'];
        }
        if ($query === null) {
            return null;
        }
        $query = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', mb_scrub($query, 'UTF-8')));
        if ($query === '' || mb_strlen($query) > 200) {
            return null;
        }
        $zoom = max(1, min(21, $zoom));
        return [
            'provider' => 'gmaps',
            'src' => 'https://www.google.com/maps?q=' . rawurlencode($query) . '&z=' . $zoom . '&output=embed',
            'link' => 'https://www.google.com/maps?q=' . rawurlencode($query),
            'label' => 'Google Maps',
        ];
    }

    /** "90", "1m30s", "1h2m3s" → segundos (máx. 24 h). */
    private static function seconds(string $t): int
    {
        if (preg_match('/^\d{1,5}$/', $t)) {
            return min(86400, (int) $t);
        }
        if (preg_match('/^(?:(\d{1,2})h)?(?:(\d{1,3})m)?(?:(\d{1,5})s)?$/', $t, $m) && $t !== '') {
            return min(86400, (int) ($m[1] ?? 0) * 3600 + (int) ($m[2] ?? 0) * 60 + (int) ($m[3] ?? 0));
        }
        return 0;
    }

    /**
     * HTML del incrustado. En el editor, solo un póster (el lienzo no carga terceros). Con
     * $consent, un aviso con un botón que carga el marco (embed.js) y un enlace para abrirlo
     * fuera; sin JavaScript queda el enlace. El origen se anota para el frame-src de la página.
     *
     * @param array{provider: string, src: string, link: string, label: string} $embed
     */
    public static function html(array $embed, string $title, bool $consent, string $ratio, RenderContext $context): string
    {
        [$name, $origin, $sandbox, $allow] = self::PROVIDERS[$embed['provider']];
        $title = $title !== '' ? $title : t('Contenido de {nombre}', ['nombre' => $name]);
        $class = 'k-embed k-embed-' . $embed['provider'] . ' k-ratio-' . str_replace(':', '-', $ratio);
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        if ($context->editor) {
            return '<div class="' . $class . '"><div class="k-embed-poster"><strong>' . $e($name) . '</strong><span>' . $e($title)
                . '</span><small>' . $e($consent ? t('Se verá en la página publicada (tras pulsar «Cargar»).') : t('Se verá en la página publicada.')) . '</small></div></div>';
        }
        $context->frames->add($origin);
        $frame = '<iframe src="' . $e($embed['src']) . '" title="' . $e($title) . '" sandbox="' . $e($sandbox) . '"'
            . ($allow !== '' ? ' allow="' . $e($allow) . '"' : '') . ' allowfullscreen loading="lazy" referrerpolicy="strict-origin-when-cross-origin"></iframe>';
        if (!$consent) {
            return '<div class="' . $class . '">' . $frame . '</div>';
        }
        return '<div class="' . $class . '" data-k-embed>'
            . '<div class="k-embed-consent"><p><strong>' . $e($title) . '</strong></p>'
            . '<p>' . $e(t('Este contenido se carga desde {nombre}, que puede usar cookies y registrar tu visita.', ['nombre' => $name])) . '</p>'
            . '<p><button type="button" class="k-button k-button-primary k-embed-load" hidden>' . $e(t('Cargar contenido de {nombre}', ['nombre' => $name])) . '</button> '
            . '<a href="' . $e($embed['link']) . '" target="_blank" rel="noopener noreferrer nofollow">' . $e(t('Abrir en {nombre}', ['nombre' => $name])) . ' ↗</a></p></div>'
            . '<template class="k-embed-frame">' . $frame . '</template></div>';
    }
}
