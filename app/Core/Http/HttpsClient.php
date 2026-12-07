<?php
declare(strict_types=1);

namespace Kalyx\Core\Http;

defined('KALYX_ENTRY') || exit;

/**
 * Cliente HTTPS saliente mínimo, sin dependencias (docs/diseno/traduccion-asistida.md, A2):
 * curl si está, si no los flujos https:// de PHP (openssl). Siempre verifica el certificado.
 *
 * Solo acepta destinos de la lista $allowedHosts que fija quien lo usa en el código: nunca una
 * URL escrita por el usuario (sin SSRF). Sin redirecciones.
 *
 * $allowedOrigins (v3, V3-a): orígenes exactos «esquema://host:puerto» que el administrador del
 * servidor escribe en el archivo de configuración (por ejemplo, un Ollama propio en la red
 * interna). Solo ahí se admiten http y un puerto; el panel no puede añadirlos.
 */
class HttpsClient
{
    public const TIMEOUT = 30;
    public const STREAM_TIMEOUT = 900;   // en total; además se corta si no llega nada en STALL_TIMEOUT
    public const STALL_TIMEOUT = 120;
    public const MAX_BYTES = 2_000_000;
    public const MAX_STREAM_BYTES = 20_000_000;

    /**
     * @param list<string> $allowedHosts
     * @param list<string> $allowedOrigins
     */
    public function __construct(private readonly array $allowedHosts, private readonly array $allowedOrigins = [])
    {
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     * @throws HttpsException sin conexión, destino no permitido o respuesta demasiado grande
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $lines = $this->prepare($url, $headers);
        return function_exists('curl_init') ? $this->curl($method, $url, $lines, $body, null) : $this->fopen($method, $url, $lines, $body, null);
    }

    /**
     * Respuesta en streaming (SSE de los modelos): con un 2xx, cada trozo recibido va a $onChunk
     * según llega y 'body' queda vacío; con otro estado no se llama a $onChunk y 'body' trae el
     * error (como mucho MAX_BYTES).
     *
     * @param array<string, string> $headers
     * @param callable(string): void $onChunk
     * @return array{status: int, body: string}
     * @throws HttpsException
     */
    public function stream(string $method, string $url, array $headers, ?string $body, callable $onChunk): array
    {
        $lines = $this->prepare($url, $headers);
        return function_exists('curl_init') ? $this->curl($method, $url, $lines, $body, $onChunk) : $this->fopen($method, $url, $lines, $body, $onChunk);
    }

    /** ¿Admite este cliente la URL? (destino de la lista o origen del archivo de configuración) */
    public function allows(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || !isset($parts['host'], $parts['scheme'])) {
            return false;
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        if ($scheme === 'https' && !isset($parts['port']) && in_array($host, $this->allowedHosts, true)) {
            return true;
        }
        if ($scheme !== 'https' && $scheme !== 'http') {
            return false;
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        return in_array($scheme . '://' . $host . ':' . $port, $this->allowedOrigins, true);
    }

    /**
     * @param array<string, string> $headers
     * @return list<string>
     */
    private function prepare(string $url, array $headers): array
    {
        if (!$this->allows($url)) {
            throw new HttpsException('Destino no permitido.');
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            if (preg_match('/[\r\n]/', $name . $value)) {
                throw new HttpsException('Cabecera no válida.');
            }
            $lines[] = $name . ': ' . $value;
        }
        $lines[] = 'User-Agent: KALYX-CMS';
        return $lines;
    }

    /**
     * @param list<string> $lines
     * @param (callable(string): void)|null $onChunk
     * @return array{status: int, body: string}
     */
    private function curl(string $method, string $url, array $lines, ?string $body, ?callable $onChunk): array
    {
        $ch = curl_init($url);
        $buffer = '';
        $total = 0;
        $status = 0;
        $max = $onChunk === null ? self::MAX_BYTES : self::MAX_STREAM_BYTES;
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT => $onChunk === null ? self::TIMEOUT : self::STREAM_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => $onChunk === null ? self::TIMEOUT : self::STALL_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // http solo para los orígenes del archivo de configuración (allows() ya lo ha comprobado)
            CURLOPT_PROTOCOLS => str_starts_with(strtolower($url), 'http://') ? CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $header) use (&$status): int {
                if (preg_match('~^HTTP/\S+\s+(\d{3})~', $header, $m)) {
                    $status = (int) $m[1]; // el último (tras un «100 Continue»)
                }
                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$buffer, &$total, &$status, $onChunk, $max): int {
                $total += strlen($chunk);
                if ($total > $max) {
                    return 0;
                }
                if ($onChunk !== null && $status >= 200 && $status < 300) {
                    $onChunk($chunk);
                } elseif (strlen($buffer) < self::MAX_BYTES) {
                    $buffer .= $chunk;
                }
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($ok === false) {
            throw new HttpsException($total > $max ? 'Respuesta demasiado grande.' : 'Sin conexión: ' . $error);
        }
        return ['status' => $code !== 0 ? $code : $status, 'body' => $buffer];
    }

    /**
     * @param list<string> $lines
     * @param (callable(string): void)|null $onChunk
     * @return array{status: int, body: string}
     */
    private function fopen(string $method, string $url, array $lines, ?string $body, ?callable $onChunk): array
    {
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL)) {
            throw new HttpsException('El hosting no permite conexiones salientes (ni curl ni allow_url_fopen).');
        }
        $context = stream_context_create([
            'http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body ?? '',
                'timeout' => $onChunk === null ? self::TIMEOUT : self::STREAM_TIMEOUT, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $fp = @fopen($url, 'rb', false, $context);
        if ($fp === false) {
            throw new HttpsException('Sin conexión: ' . (error_get_last()['message'] ?? ''));
        }
        $status = 0;
        foreach (stream_get_meta_data($fp)['wrapper_data'] ?? [] as $h) {
            if (is_string($h) && preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        $streaming = $onChunk !== null && $status >= 200 && $status < 300;
        $max = $streaming ? self::MAX_STREAM_BYTES : self::MAX_BYTES;
        $data = '';
        $total = 0;
        while (!feof($fp)) {
            $chunk = fread($fp, 8192);
            if ($chunk === false) {
                break;
            }
            $total += strlen($chunk);
            if ($total > $max) {
                fclose($fp);
                throw new HttpsException('Respuesta demasiado grande.');
            }
            if ($streaming) {
                if ($chunk !== '') {
                    $onChunk($chunk);
                }
            } else {
                $data .= $chunk;
            }
        }
        fclose($fp);
        return ['status' => $status, 'body' => $data];
    }
}
