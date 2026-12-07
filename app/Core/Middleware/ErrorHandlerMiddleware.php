<?php
declare(strict_types=1);

namespace Kalyx\Core\Middleware;

use Kalyx\Core\Config;
use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\MiddlewareInterface;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\Escaper;
use Kalyx\Core\Support\Logger;
use Throwable;

defined('KALYX_ENTRY') || exit;

/**
 * Convierte excepciones en respuestas. Nunca expone trazas ni mensajes internos
 * salvo que app.debug = true; los errores no controlados se registran con un id de incidente.
 */
final class ErrorHandlerMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        try {
            return $next($request);
        } catch (HttpException $e) {
            $response = $this->render($request, $e->status(), $e->getMessage());
            foreach ($e->headers() as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
            return $response;
        } catch (Throwable $e) {
            $incident = bin2hex(random_bytes(6));
            $this->logger->error($e->getMessage(), [
                'incident' => $incident,
                'exception' => $e::class,
                'file' => $e->getFile() . ':' . $e->getLine(),
                'method' => $request->method(),
                'path' => $request->path(),
                'previous' => $e->getPrevious()?->getMessage(),
                'trace' => array_slice(explode("\n", $e->getTraceAsString()), 0, 15),
            ]);
            $message = $this->config->get('app.debug') === true
                ? $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine()
                : t('Error interno del servidor.');
            return $this->render($request, 500, $message, $incident);
        }
    }

    private function render(Request $request, int $status, string $message, ?string $incident = null): Response
    {
        if (($request->path() === '/api' || str_starts_with($request->path(), '/api/')) && class_exists(\Kalyx\Api\ApiProblem::class)) {
            // API REST (v4): RFC 9457.
            return \Kalyx\Api\ApiProblem::respond($status, $message, array_filter(['incident' => $incident]));
        }
        if ($request->wantsJson()) {
            return Response::json(array_filter(['error' => $message, 'incident' => $incident]), $status);
        }
        $nonce = Escaper::attr($request->attribute(SecurityHeadersMiddleware::NONCE_ATTRIBUTE, ''));
        $msg = Escaper::html($message);
        $ref = $incident !== null ? '<p class="ref">' . Escaper::html(t('Referencia: {ref}', ['ref' => $incident])) . '</p>' : '';
        $lang = Escaper::attr(\Kalyx\Core\I18n\Translator::current()->locale());

        return Response::html(<<<HTML
            <!DOCTYPE html>
            <html lang="{$lang}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
            <title>{$status} · KALYX</title>
            <style nonce="{$nonce}">
            body{font-family:system-ui,sans-serif;background:#0f172a;color:#e2e8f0;display:grid;place-items:center;min-height:100vh;margin:0;padding:1rem}
            main{max-width:32rem;text-align:center}h1{font-size:4rem;margin:0;color:#38bdf8}.ref{color:#64748b;font-size:.8rem}
            </style></head>
            <body><main><h1>{$status}</h1><p>{$msg}</p>{$ref}</main></body></html>
            HTML, $status);
    }
}
