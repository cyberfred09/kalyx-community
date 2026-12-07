<?php
declare(strict_types=1);

namespace Modules\Translation\Domain;

use Kalyx\Core\Http\HttpsClient;
use Kalyx\Core\Http\HttpsException;

defined('KALYX_ENTRY') || exit;

/** Llamadas JSON a los proveedores con errores traducidos para el usuario. */
final class Http
{
    /** Destinos fijos de todos los proveedores (A2). */
    public const HOSTS = ['api.mymemory.translated.net', 'api-free.deepl.com', 'api.deepl.com', 'api.cognitive.microsofttranslator.com'];

    public function __construct(private readonly HttpsClient $client)
    {
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, json: mixed}
     */
    public function json(string $method, string $url, array $headers = [], mixed $body = null): array
    {
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        $headers['Accept'] = 'application/json';
        try {
            $res = $this->client->request($method, $url, $headers, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        } catch (HttpsException $e) {
            throw new TranslationException(t('No se pudo conectar con el servicio de traducción ({detalle}). Puede que el hosting bloquee las conexiones salientes.', ['detalle' => $e->getMessage()]));
        }
        return ['status' => $res['status'], 'json' => json_decode($res['body'], true, 64)];
    }

    /** Mensaje para errores HTTP comunes. */
    public static function fail(int $status, string $label): TranslationException
    {
        return new TranslationException(match (true) {
            $status === 401 || $status === 403 => t('{proveedor} rechaza la clave: revísala en la configuración.', ['proveedor' => $label]),
            $status === 429 => t('{proveedor}: demasiadas peticiones; prueba dentro de un rato.', ['proveedor' => $label]),
            $status === 456 => t('{proveedor}: se ha agotado el cupo de caracteres de este mes.', ['proveedor' => $label]),
            default => t('{proveedor} respondió con un error ({codigo}).', ['proveedor' => $label, 'codigo' => $status]),
        });
    }
}
