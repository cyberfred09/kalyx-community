<?php
declare(strict_types=1);

namespace Kalyx\Core;

use Closure;
use Kalyx\Core\Database\Connection;
use Kalyx\Core\Database\MigrationRunner;
use Kalyx\Core\Database\SchemaStatus;
use Kalyx\Core\Http\Pipeline;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Middleware\CsrfMiddleware;
use Kalyx\Core\Modules\ModuleRegistry;
use Kalyx\Core\Middleware\ErrorHandlerMiddleware;
use Kalyx\Core\Middleware\ForceHttpsMiddleware;
use Kalyx\Core\Middleware\InstallGuardMiddleware;
use Kalyx\Core\Middleware\MaintenanceMiddleware;
use Kalyx\Core\Middleware\RbacMiddleware;
use Kalyx\Core\Middleware\SecurityHeadersMiddleware;
use Kalyx\Core\Middleware\StartSessionMiddleware;
use Kalyx\Core\Router\Route;
use Kalyx\Core\Router\Router;
use Kalyx\Core\Scheduler\Scheduler;
use Kalyx\Core\Security\Crypto;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Core\Support\AfterResponse;
use Kalyx\Core\Support\Logger;
use Throwable;

defined('KALYX_ENTRY') || exit;

/**
 * Kernel HTTP de KALYX.
 *
 * Flujo: SecurityHeaders → ErrorHandler → InstallGuard → StartSession → Csrf → Maintenance
 *        → Router → [middlewares de ruta → Rbac] → Action
 * Después de enviar la respuesta: terminate() → planificador interno (ADR-0034).
 */
final class Application
{
    public const VERSION = '5.0.0';

    /** Última migración que necesita esta versión del código (el Wizard y `kalyx migrate` no pasan de aquí). */
    public const SCHEMA_VERSION = '0401_v5_post_sources';

    /** @var list<class-string<Http\MiddlewareInterface>> */
    private const GLOBAL_MIDDLEWARE = [
        SecurityHeadersMiddleware::class,
        ErrorHandlerMiddleware::class,
        InstallGuardMiddleware::class,
        ForceHttpsMiddleware::class,
        StartSessionMiddleware::class,
        CsrfMiddleware::class,
        MaintenanceMiddleware::class,
    ];

    private readonly Container $container;

    public function __construct(private readonly string $root)
    {
        $this->container = $c = new Container();
        $c->instance(Container::class, $c);
        $c->instance(self::class, $this);

        $config = Config::load($root . '/config');
        $c->instance(Config::class, $config);
        date_default_timezone_set((string) $config->get('app.timezone', 'UTC'));
        I18n\Translator::debug((bool) $config->get('app.i18n_debug', false));

        $c->set(Logger::class, static fn (): Logger => new Logger($root . '/storage/logs'));
        $c->set(Connection::class, static fn (): Connection => new Connection((array) $config->get('database', [])));
        $c->set(AfterResponse::class, static fn (Container $c): AfterResponse => new AfterResponse($c->get(Logger::class)));
        $c->set(RateLimiter::class, static fn (): RateLimiter => new RateLimiter($root . '/storage/cache/ratelimit'));
        $c->set(Http\CircuitBreaker::class, static fn (): Http\CircuitBreaker => new Http\CircuitBreaker($root . '/storage/cache/circuits'));
        $c->set(Crypto::class, static fn (): Crypto => Crypto::fromBase64((string) $config->get('app.key', '')));
        // Traducción de la interfaz (ADR-0042): traductor base en el idioma de origen.
        $c->set(I18n\Translator::class, static fn (): I18n\Translator => new I18n\Translator($root));
        $c->set(MigrationRunner::class, static fn (Container $c): MigrationRunner => new MigrationRunner($c->get(Connection::class), $root . '/database/migrations'));
        $c->set(SchemaStatus::class, static fn (Container $c): SchemaStatus => new SchemaStatus($c->get(MigrationRunner::class), self::SCHEMA_VERSION, $root . '/storage/cache/schema.version'));
        // Módulos nativos (ADR-0031): sus servicios, rutas, menú, permisos y widgets.
        // Más los creados por la IA y aprobados (V3-f2), solo si su marca y sus archivos cuadran.
        $modules = ModuleRegistry::load($root . '/modules',
            // Sin el agente de desarrollo (Community, ADR-0059), no hay módulos de la IA.
            class_exists(\Kalyx\Domain\Agent\Developer\Runtime\CustomModules::class)
                ? \Kalyx\Domain\Agent\Developer\Runtime\CustomModules::load($root, (string) $config->get('app.key', '')) : null);
        $c->instance(ModuleRegistry::class, $modules);
        $modules->resolveEnabledWith(static function () use ($c, $root): array {
            if (!is_file($root . '/storage/installed.lock')) {
                return [];
            }
            $value = $c->get(\Kalyx\Domain\Site\SiteSettings::class)->get(ModuleRegistry::SETTING, []);
            return is_array($value) ? $value : [];
        });
        $c->set(Router::class, static function () use ($root, $modules, $c): Router {
            $router = new Router();
            (require $root . '/app/routes.php')($router, $modules, $c);
            return $router;
        });
        (require $root . '/app/services.php')($c);
        $modules->registerServices($c);
    }

    public function root(): string
    {
        return $this->root;
    }

    public function container(): Container
    {
        return $this->container;
    }

    public function isInstalled(): bool
    {
        return is_file($this->root . '/storage/installed.lock');
    }

    public function handle(Request $request): Response
    {
        $this->container->instance(Request::class, $request);
        // Idioma de la petición (ADR-0042): el del sitio, resuelto solo si se traduce algo; el
        // panel lo cambia por el del usuario al autenticarlo y el Wizard por el elegido en él.
        I18n\Translator::use($this->isInstalled()
            ? fn (): I18n\Translator => $this->container->get(\Kalyx\Domain\Site\Locale::class)->site()
            : null);
        try {
            return (new Pipeline($this->container))->run(
                $request,
                self::GLOBAL_MIDDLEWARE,
                fn (Request $r): Response => $this->dispatch($r)
            );
        } catch (Throwable $e) {
            // Último recurso: fallo antes de que ErrorHandlerMiddleware pudiera actuar.
            error_log(sprintf('[KALYX] %s: %s @ %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
            return Response::text('Error interno del servidor.', 500);
        }
    }

    /**
     * Trabajo después de enviar la respuesta: lo pendiente en AfterResponse (p. ej. el correo de
     * recuperación, ADR-0047) y las tareas periódicas, si toca (ADR-0034). El visitante no espera:
     * con PHP-FPM la conexión se cierra antes (fastcgi_finish_request); con otros SAPI la respuesta
     * ya lleva Content-Length si hay trabajo pendiente, y el planificador se limita a WEB_BUDGET
     * segundos, como mucho una vez cada 15 minutos.
     */
    public function terminate(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        try {
            $after = $this->container->get(AfterResponse::class);
            /** @var Scheduler|null $scheduler */
            $scheduler = null;
            if ($this->isInstalled()) {
                $candidate = $this->container->get(Scheduler::class);
                if ($candidate->shouldTrigger() && $this->container->get(SchemaStatus::class)->isCurrent()) {
                    $scheduler = $candidate;
                }
            }
            if (!$after->pending() && $scheduler === null) {
                return;
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close(); // no bloquear otras peticiones del mismo usuario
            }
            ignore_user_abort(true);
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } else {
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
                flush();
            }
            @set_time_limit(120);
            $after->run();
            $scheduler?->run();
        } catch (Throwable $e) {
            error_log(sprintf('[KALYX] Tras la respuesta: %s: %s', $e::class, $e->getMessage()));
        }
    }

    private function dispatch(Request $request): Response
    {
        /** @var Router $router */
        $router = $this->container->get(Router::class);
        [$route, $params] = $router->match($request->method(), $request->path());

        $request = $request->withAttribute('_route', $route);
        foreach ($params as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        return (new Pipeline($this->container))->run(
            $request,
            // Primero los middlewares de la ruta (p. ej. autenticación), después el control RBAC.
            [...$route->getMiddleware(), RbacMiddleware::class],
            fn (Request $r): Response => $this->callHandler($route, $r)
        );
    }

    private function callHandler(Route $route, Request $request): Response
    {
        $handler = $route->handler;
        $result = match (true) {
            $handler instanceof Closure => $handler($request),
            is_string($handler) => $this->container->make($handler)($request),
            is_array($handler) && count($handler) === 2 => $this->container->make($handler[0])->{$handler[1]}($request),
            default => throw new \LogicException("Handler inválido para la ruta {$route->pattern}"),
        };

        if ($result instanceof Response) {
            return $result;
        }
        if (is_string($result)) {
            return Response::html($result);
        }
        throw new \LogicException("La ruta {$route->pattern} no devolvió una Response.");
    }
}
