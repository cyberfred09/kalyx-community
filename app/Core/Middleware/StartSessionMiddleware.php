<?php
declare(strict_types=1);

namespace Kalyx\Core\Middleware;

use Kalyx\Core\Application;
use Kalyx\Core\Http\MiddlewareInterface;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\Session;

defined('KALYX_ENTRY') || exit;

/**
 * Arranca la sesión con la cookie limitada a la carpeta de instalación
 * (p. ej. /kalyx/), aislada de otras aplicaciones del mismo dominio.
 */
final class StartSessionMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Session $session,
        private readonly Application $app,
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        $this->session->configure(
            $request->isSecure(),
            $this->app->root() . '/storage/sessions',
            $request->basePath() . '/',
            $request->cookie(Session::COOKIE_NAME) !== null
        );
        return $next($request);
    }
}
