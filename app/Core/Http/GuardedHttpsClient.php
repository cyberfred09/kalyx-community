<?php
declare(strict_types=1);

namespace Kalyx\Core\Http;

defined('KALYX_ENTRY') || exit;

/**
 * HttpsClient con circuit breaker por host (v4, V4-e2): si un proveedor deja de responder, las
 * llamadas siguientes fallan al momento («circuito abierto») en lugar de esperar el tiempo de
 * espera completo cada vez. Cuentan como fallo: sin conexión, tiempo agotado y 5xx. Un 4xx (clave
 * mal puesta, límite del proveedor) no cuenta: el destino responde.
 */
final class GuardedHttpsClient extends HttpsClient
{
    public function __construct(private readonly HttpsClient $inner, private readonly CircuitBreaker $breaker, private readonly string $prefix)
    {
        parent::__construct([]);
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        return $this->guard($url, fn (): array => $this->inner->request($method, $url, $headers, $body));
    }

    public function stream(string $method, string $url, array $headers, ?string $body, callable $onChunk): array
    {
        return $this->guard($url, fn (): array => $this->inner->stream($method, $url, $headers, $body, $onChunk));
    }

    public function allows(string $url): bool
    {
        return $this->inner->allows($url);
    }

    /**
     * @param callable(): array{status: int, body: string} $call
     * @return array{status: int, body: string}
     */
    private function guard(string $url, callable $call): array
    {
        if (!$this->inner->allows($url)) {
            return $call(); // destino no permitido: lo rechaza el cliente, no es un fallo del destino
        }
        $key = $this->prefix . ':' . strtolower((string) parse_url($url, PHP_URL_HOST));
        if (!$this->breaker->allow($key)) {
            throw new HttpsException(t('El servicio no responde desde hace un rato: se volverá a probar en {n} s.', ['n' => max(1, $this->breaker->retryIn($key))]));
        }
        try {
            $result = $call();
        } catch (HttpsException $e) {
            $this->breaker->failure($key);
            throw $e;
        }
        if ($result['status'] >= 500) {
            $this->breaker->failure($key);
        } else {
            $this->breaker->success($key);
        }
        return $result;
    }
}
