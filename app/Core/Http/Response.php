<?php
declare(strict_types=1);

namespace Kalyx\Core\Http;

defined('KALYX_ENTRY') || exit;

/**
 * Respuesta HTTP inmutable.
 */
final class Response
{
    /** @var array<string, array{0: string, 1: string}> nombre en minúsculas => [nombre original, valor] */
    private array $headers = [];

    /** Archivo que se envía por trozos en send() en lugar del cuerpo (file()). */
    private ?string $file = null;
    /** Productor de una respuesta por trozos (stream()): recibe la función que emite cada trozo. */
    private ?\Closure $producer = null;

    /** @param array<string, string> $headers */
    public function __construct(
        private string $body = '',
        private int $status = 200,
        array $headers = [],
    ) {
        foreach ($headers as $name => $value) {
            $this->headers[strtolower($name)] = [$name, $value];
        }
    }

    /**
     * Respuesta que se genera mientras se envía (v3, V3-c: SSE del asistente). El productor se
     * ejecuta en send(), después de los middlewares; cada trozo sale con flush(). En los tests,
     * body() lo ejecuta y devuelve todo lo emitido.
     *
     * @param callable(callable(string): void): void $producer
     */
    public static function stream(callable $producer, string $contentType = 'text/event-stream; charset=utf-8'): self
    {
        $r = new self('', 200, ['Content-Type' => $contentType, 'Cache-Control' => 'no-cache, no-store', 'X-Accel-Buffering' => 'no']);
        $r->producer = \Closure::fromCallable($producer);
        return $r;
    }

    public function isStream(): bool
    {
        return $this->producer !== null;
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function text(string $text, int $status = 200): self
    {
        return new self($text, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        $json = json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        return new self($json, $status, ['Content-Type' => 'application/json; charset=utf-8']);
    }

    /**
     * Redirección a una URL absoluta http(s). Solo para destinos que fija el propio sitio (la
     * dirección configurada, ADR-0046), nunca para valores de la petición.
     */
    public static function redirectAbsolute(string $url, int $status = 301): self
    {
        if (!preg_match('~^https?://[^/\s?#\\\\]+~i', $url) || preg_match('/[\x00-\x20\x7F\\\\]/', $url)) {
            throw new \InvalidArgumentException('Redirección no permitida: URL absoluta no válida.');
        }
        return new self('', $status, ['Location' => $url]);
    }

    /**
     * Descarga de un archivo del servidor, enviado por trozos (sin cargarlo en memoria). La ruta
     * la decide siempre el servidor; $downloadName se limita a caracteres seguros.
     */
    public static function file(string $path, string $downloadName, string $contentType = 'application/octet-stream'): self
    {
        $name = (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $downloadName);
        $response = new self('', 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Content-Length' => (string) (int) @filesize($path),
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->file = $path;
        return $response;
    }

    public function filePath(): ?string
    {
        return $this->file;
    }

    /**
     * Redirección interna. Solo admite rutas locales para evitar Open Redirect.
     */
    public static function redirect(string $location, int $status = 302): self
    {
        if (!str_starts_with($location, '/') || str_starts_with($location, '//') || str_contains($location, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $location)) {
            throw new \InvalidArgumentException('Redirección no permitida: solo se aceptan rutas locales.');
        }
        return new self('', $status, ['Location' => $location]);
    }

    /**
     * Redirección a un destino externo **fijo** (p. ej. la autorización OAuth de Google): solo https
     * y solo hosts de la lista que da el código, nunca una URL elegida por el usuario.
     *
     * @param list<string> $allowedHosts
     */
    public static function away(string $url, array $allowedHosts, int $status = 302): self
    {
        $p = parse_url($url);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || !in_array(strtolower((string) ($p['host'] ?? '')), $allowedHosts, true)
            || isset($p['user']) || isset($p['port']) || preg_match('/[\x00-\x1F\x7F\s\\\\]/', $url)) {
            throw new \InvalidArgumentException('Redirección externa no permitida.');
        }
        return new self('', $status, ['Location' => $url]);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        if ($this->producer !== null) {
            $out = '';
            ($this->producer)(static function (string $chunk) use (&$out): void {
                $out .= $chunk;
            });
            $this->producer = null;
            $this->body = $out;
        }
        return $this->body;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][1] ?? null;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        $out = [];
        foreach ($this->headers as [$name, $value]) {
            $out[$name] = $value;
        }
        return $out;
    }

    public function withHeader(string $name, string $value): self
    {
        if (preg_match('/[\r\n\0]/', $name . $value)) {
            throw new \InvalidArgumentException('Cabecera HTTP con caracteres de control no permitida.');
        }
        $clone = clone $this;
        $clone->headers[strtolower($name)] = [$name, $value];
        return $clone;
    }

    public function withBody(string $body): self
    {
        $clone = clone $this;
        $clone->body = $body;
        return $clone;
    }

    public function withoutHeader(string $name): self
    {
        $clone = clone $this;
        unset($clone->headers[strtolower($name)]);
        return $clone;
    }

    public function withStatus(int $status): self
    {
        $clone = clone $this;
        $clone->status = $status;
        return $clone;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            header_remove('X-Powered-By');
            http_response_code($this->status);
            foreach ($this->headers as [$name, $value]) {
                // Set-Cookie se añade: reemplazar borraría la cookie de sesión que PHP ya haya puesto.
                header("{$name}: {$value}", strcasecmp($name, 'Set-Cookie') !== 0);
            }
        }
        if ($this->producer !== null) {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            @ini_set('zlib.output_compression', '0');
            ($this->producer)(static function (string $chunk): void {
                echo $chunk;
                flush();
            });
            return;
        }
        if ($this->file !== null) {
            $in = @fopen($this->file, 'rb');
            if ($in !== false) {
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
                while (!feof($in)) {
                    echo (string) fread($in, 1048576);
                    flush();
                }
                fclose($in);
            }
            return;
        }
        echo $this->body;
    }
}
