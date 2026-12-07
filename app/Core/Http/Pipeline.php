<?php
declare(strict_types=1);

namespace Kalyx\Core\Http;

use Kalyx\Core\Container;

defined('KALYX_ENTRY') || exit;

/**
 * Ejecuta una cadena de middlewares (cebolla) alrededor de un manejador final.
 * Los middlewares se resuelven perezosamente desde el contenedor.
 */
final class Pipeline
{
    public function __construct(private readonly Container $container)
    {
    }

    /**
     * @param list<class-string<MiddlewareInterface>|MiddlewareInterface> $middlewares
     * @param callable(Request): Response $core
     */
    public function run(Request $request, array $middlewares, callable $core): Response
    {
        $next = $core;
        foreach (array_reverse($middlewares) as $middleware) {
            $next = function (Request $request) use ($middleware, $next): Response {
                $instance = is_string($middleware) ? $this->container->get($middleware) : $middleware;
                if (!$instance instanceof MiddlewareInterface) {
                    throw new \LogicException('Middleware inválido: ' . get_debug_type($instance));
                }
                return $instance->process($request, $next);
            };
        }
        return $next($request);
    }
}
