<?php
declare(strict_types=1);

namespace Kalyx\Core\Middleware;

use Kalyx\Core\Container;
use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\MiddlewareInterface;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Router\Route;
use Kalyx\Core\Security\Auth;
use Kalyx\Core\Security\Rbac;

defined('KALYX_ENTRY') || exit;

/**
 * Aplica el permiso declarado en la ruta con ->can('permiso').
 * Rbac (y por tanto la BD) solo se resuelve si la ruta exige permiso.
 */
final class RbacMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Container $container,
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        $route = $request->attribute('_route');
        $permission = $route instanceof Route ? $route->getPermission() : null;
        if ($permission === null) {
            return $next($request);
        }

        $userId = $this->auth->id();
        if ($userId === null) {
            throw new HttpException(401);
        }
        if (!$this->container->get(Rbac::class)->can($userId, $permission)) {
            throw new HttpException(403);
        }
        return $next($request);
    }
}
