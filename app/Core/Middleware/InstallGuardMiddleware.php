<?php
declare(strict_types=1);

namespace Kalyx\Core\Middleware;

use Kalyx\Core\Application;
use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\MiddlewareInterface;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;

defined('KALYX_ENTRY') || exit;

/**
 * - Sin instalar: cualquier ruta redirige al Wizard /install.
 * - Instalado: /install deja de existir (404), bloqueado por storage/installed.lock.
 */
final class InstallGuardMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Application $app)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        $isInstallerPath = $request->path() === '/install' || str_starts_with($request->path(), '/install/');

        if ($this->app->isInstalled()) {
            if ($isInstallerPath) {
                throw new HttpException(404);
            }
            return $next($request);
        }

        if (!$isInstallerPath) {
            return Response::redirect($request->url('/install'));
        }
        return $next($request);
    }
}
