<?php
declare(strict_types=1);

namespace Kalyx\Core\Http;

defined('KALYX_ENTRY') || exit;

/**
 * Petición HTTP inmutable.
 *
 * Calcula la ruta interna independientemente de dónde esté instalado el CMS:
 *   - DocumentRoot = kalyx/public        → /install
 *   - Subcarpeta con reescritura          → /kalyx/install         → /install
 *   - Acceso directo a /public            → /kalyx/public/install  → /install
 *   - Sin mod_rewrite (PATH_INFO)         → /kalyx/index.php/install → /install
 */
final class Request
{
    /**
     * @param array<string, mixed>  $query
     * @param array<string, mixed>  $post
     * @param array<string, mixed>  $server
     * @param array<string, string> $cookies
     * @param array<string, mixed>  $files
     * @param array<string, string> $headers  claves en minúsculas
     * @param array<string, mixed>  $attributes
     */
    private function __construct(
        private readonly string $method,
        private readonly string $path,
        private readonly string $basePath,
        private readonly array $query,
        private readonly array $post,
        private readonly array $server,
        private readonly array $cookies,
        private readonly array $files,
        private readonly array $headers,
        private readonly string $body,
        private array $attributes = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        return self::fromParts($_SERVER, $_GET, $_POST, $_COOKIE, $_FILES, (string) file_get_contents('php://input'));
    }

    /**
     * Construye una petición sintética (tests, subpeticiones).
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $server
     * @param array<string, string> $cookies
     */
    public static function create(string $method, string $uri, array $post = [], array $server = [], string $body = '', array $cookies = [], array $files = []): self
    {
        $server += [
            'REQUEST_METHOD' => strtoupper($method),
            'REQUEST_URI' => $uri,
            'SCRIPT_NAME' => '/index.php',
            'QUERY_STRING' => (string) parse_url($uri, PHP_URL_QUERY),
        ];
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        return self::fromParts($server, $query, $post, $cookies, $files, $body);
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, mixed> $cookies
     * @param array<string, mixed> $files
     */
    private static function fromParts(array $server, array $query, array $post, array $cookies, array $files, string $body): self
    {
        [$basePath, $path] = self::resolvePaths(
            (string) ($server['REQUEST_URI'] ?? '/'),
            (string) ($server['SCRIPT_NAME'] ?? '/index.php')
        );

        $headers = [];
        foreach ($server as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string) $key, 5)))] = (string) $value;
            }
        }
        // Authorization con PHP-FPM/CGI: la pasa public/.htaccess como variable de entorno (API, v4).
        if (!isset($headers['authorization']) && isset($server['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = (string) $server['REDIRECT_HTTP_AUTHORIZATION'];
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
            if (isset($server[$key])) {
                $headers[$name] = (string) $server[$key];
            }
        }

        return new self(
            strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')),
            $path,
            $basePath,
            $query,
            $post,
            $server,
            array_map('strval', array_filter($cookies, 'is_scalar')),
            $files,
            $headers,
            $body,
        );
    }

    /** @return array{0: string, 1: string} [basePath, path] */
    private static function resolvePaths(string $requestUri, string $scriptName): array
    {
        $uriPath = (string) parse_url($requestUri, PHP_URL_PATH);
        $uriPath = rawurldecode($uriPath === '' ? '/' : $uriPath);
        if (str_contains($uriPath, "\0")) {
            $uriPath = '/';
        }

        $scriptDir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
        $basePath = str_ends_with($scriptDir, '/public') ? substr($scriptDir, 0, -strlen('/public')) : $scriptDir;

        // El orden importa: del prefijo más largo al más corto.
        foreach ([$scriptName, $scriptDir, $basePath] as $prefix) {
            if ($prefix !== '' && ($uriPath === $prefix || str_starts_with($uriPath, $prefix . '/'))) {
                $uriPath = substr($uriPath, strlen($prefix));
                break;
            }
        }

        // /index.php/ruta también es válido cuando mod_rewrite está activo.
        if ($uriPath === '/index.php' || str_starts_with($uriPath, '/index.php/')) {
            $uriPath = substr($uriPath, strlen('/index.php'));
        }

        $path = '/' . trim($uriPath, '/');
        return [$basePath, $path];
    }

    public function method(): string
    {
        return $this->method;
    }

    /** Ruta interna relativa al CMS, siempre con "/" inicial y sin "/" final. */
    public function path(): string
    {
        return $this->path;
    }

    /** Prefijo público de la instalación ("" o "/kalyx"). */
    public function basePath(): string
    {
        return $this->basePath;
    }

    /** Construye una URL interna respetando la carpeta de instalación. */
    public function url(string $path = '/'): string
    {
        return $this->basePath . '/' . ltrim($path, '/');
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->post[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function allInput(): array
    {
        return $this->post;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function cookie(string $name, ?string $default = null): ?string
    {
        return $this->cookies[$name] ?? $default;
    }

    /** @return array<string, mixed> */
    public function files(): array
    {
        return $this->files;
    }

    public function server(string $key, mixed $default = null): mixed
    {
        return $this->server[$key] ?? $default;
    }

    public function body(): string
    {
        return $this->body;
    }

    /**
     * HTTPS directo. No se confía en X-Forwarded-Proto sin una lista de proxies de confianza.
     */
    public function isSecure(): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));
        return ($https !== '' && $https !== 'off') || (string) ($this->server['SERVER_PORT'] ?? '') === '443';
    }

    public function ip(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function userAgent(): string
    {
        return substr((string) ($this->header('user-agent') ?? ''), 0, 512);
    }

    public function wantsJson(): bool
    {
        return str_contains((string) $this->header('accept'), 'application/json')
            || str_starts_with($this->path, '/api/');
    }

    public function attribute(string $name, mixed $default = null): mixed
    {
        return $this->attributes[$name] ?? $default;
    }

    public function withAttribute(string $name, mixed $value): self
    {
        $clone = clone $this;
        $clone->attributes[$name] = $value;
        return $clone;
    }
}
