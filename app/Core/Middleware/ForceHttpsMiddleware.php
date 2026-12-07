<?php
declare(strict_types=1);

namespace Kalyx\Core\Middleware;

use Kalyx\Core\Application;
use Kalyx\Core\Http\MiddlewareInterface;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Support\Logger;
use Kalyx\Domain\Site\SiteIdentity;

defined('KALYX_ENTRY') || exit;

/**
 * «Forzar HTTPS» (ADR-0046, D5). Va antes de la sesión: sobre HTTP no se llega a crear cookie.
 *
 * - GET y HEAD: 301 a la dirección del sitio + la misma ruta y consulta. El destino es siempre
 *   la dirección configurada, nunca la cabecera Host: no hay redirección abierta.
 * - Otros métodos: 403, para no reenviar un formulario por una conexión sin cifrar.
 * - Si no se pueden leer los ajustes (BD caída, sin instalar), deja pasar: es una cuestión de
 *   disponibilidad y el navegador que ya visitó el sitio por HTTPS sigue protegido por HSTS.
 */
final class ForceHttpsMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Application $app,
        private readonly SiteIdentity $identity,
        private readonly Logger $logger,
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        if ($request->isSecure() || !$this->app->isInstalled()) {
            return $next($request);
        }
        try {
            $force = $this->identity->forceHttps();
            $base = $force ? (string) $this->identity->url() : '';
        } catch (\Throwable $e) {
            $this->logger->warning('Forzar HTTPS: no se pudieron leer los ajustes', ['error' => $e->getMessage()]);
            return $next($request);
        }
        if (!$force) {
            return $next($request);
        }
        if (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            return Response::html('<!DOCTYPE html><meta charset="utf-8"><title>HTTPS</title><p>'
                . htmlspecialchars(t('Este sitio solo acepta conexiones seguras. Vuelve a abrirlo con {url}', ['url' => $base]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</p>', 403)->withHeader('Cache-Control', 'no-store');
        }
        // La ruta llega decodificada: se vuelve a codificar por tramos (espacios, acentos…).
        $path = implode('/', array_map('rawurlencode', explode('/', $request->path())));
        $query = (string) $request->server('QUERY_STRING', '');
        $query = preg_match('/^[^\x00-\x20\x7F#]*$/', $query) ? $query : '';
        return Response::redirectAbsolute($base . $path . ($query !== '' ? '?' . $query : ''), 301)
            ->withHeader('Cache-Control', 'no-store');
    }
}
