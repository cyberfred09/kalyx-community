<?php
declare(strict_types=1);

namespace Kalyx\Core\Middleware;

use Kalyx\Core\Container;
use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\MiddlewareInterface;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Router\Router;
use Kalyx\Core\Security\Csrf;

defined('KALYX_ENTRY') || exit;

/**
 * Exige token CSRF válido en todo método que modifica estado.
 * Acepta el campo de formulario "_csrf" o la cabecera X-CSRF-Token (fetch/XHR).
 */
final class CsrfMiddleware implements MiddlewareInterface
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(private readonly Csrf $csrf, private readonly Container $container)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        if (!in_array($request->method(), self::SAFE_METHODS, true) && $this->requiresSessionToken($request)) {
            $candidate = $request->input(Csrf::FIELD) ?? $request->header(Csrf::HEADER);
            if (!$this->csrf->validate($candidate)) {
                throw new HttpException(403, t('El formulario ha caducado o no es válido. Recarga la página e inténtalo de nuevo.'));
            }
        }
        return $next($request);
    }

    /** Solo las rutas declaradas con withoutSessionCsrf() (que validan su propio token) se omiten. */
    private function requiresSessionToken(Request $request): bool
    {
        // La API (v4) no usa la sesión ni las cookies: se autentica con un token Bearer.
        if ($request->path() === '/api' || str_starts_with($request->path(), '/api/')) {
            return false;
        }
        try {
            [$route] = $this->container->get(Router::class)->match($request->method(), $request->path());
        } catch (HttpException) {
            return true; // 404/405: lo resolverá el enrutado; aquí se exige el token igualmente
        }
        return $route->requiresSessionCsrf();
    }
}
