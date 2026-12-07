<?php
declare(strict_types=1);

namespace Kalyx\Core\Modules;

use Kalyx\Core\Container;
use Kalyx\Core\Router\Router;

defined('KALYX_ENTRY') || exit;

/**
 * Módulos nativos cargados desde modules/<Nombre>/module.php (ADR-0031). Cada manifiesto es un
 * array con: name, label y, opcionalmente, services(Container), admin(Router) (rutas del panel,
 * ya dentro de /admin con sesión), public(Router), nav (menú del panel), permissions
 * (permiso => [descripción, roles]), widgets(Container) (lista de WidgetInterface) y commands
 * (nombre => [descripción, callable(Container, array $options, callable $out): int]) para `php kalyx`
 * y tasks (nombre => [etiqueta, segundos, callable(Container): string]) para el planificador (ADR-0034).
 *
 * Módulos opcionales (docs/diseno/traduccion-asistida.md, A1): con 'optional' => true el módulo
 * viene en el paquete pero no aporta rutas, menú, widgets, comandos ni tareas hasta que se
 * activa en Ajustes → Módulos. Sus servicios y permisos sí se registran siempre (los permisos,
 * para poder asignarlos antes de activarlo).
 *
 * Dependencias (v2, comercio C1): 'requires' => [módulos]. Un módulo cuyas dependencias no están
 * activas tampoco lo está, aunque figure en modules.enabled. Las comprobaciones para activarlo
 * ('checks') las valida ModuleRequirements.
 *
 * Módulos creados por la IA (v3, V3-f2; R30): llegan de CustomModules ya verificados, con
 * 'custom' => Nombre. Siempre opcionales; sin servicios; sus rutas se registran primero en un router
 * aparte y solo se copian si van bajo /admin/custom/{nombre} (con un permiso suyo y la sesión del
 * panel) o /custom/{nombre}, con un controlador del propio módulo y el CSRF de la sesión. Si su
 * manifiesto, sus rutas o sus widgets fallan, el módulo se apaga en esa petición (failures()).
 */
final class ModuleRegistry
{
    /** @param list<array<string, mixed>> $modules */
    public const SETTING = 'modules.enabled';

    /** @var (\Closure(): list<string>)|null módulos opcionales activos (se lee al primer uso) */
    private ?\Closure $enabledResolver = null;
    /** @var list<string>|null */
    private ?array $enabled = null;

    /** @var array<string, string> módulos de la IA que no se han podido cargar o registrar => motivo */
    private array $failures;

    /** @param array<string, string> $failures */
    public function __construct(private readonly array $modules, array $failures = [])
    {
        $this->failures = $failures;
    }

    /** @return array<string, string> */
    public function failures(): array
    {
        return $this->failures;
    }

    /** @param \Closure(): list<string> $resolver */
    public function resolveEnabledWith(\Closure $resolver): void
    {
        $this->enabledResolver = $resolver;
        $this->enabled = null;
    }

    public function isOptional(string $name): bool
    {
        foreach ($this->modules as $m) {
            if ($m['name'] === $name) {
                return (bool) ($m['optional'] ?? false);
            }
        }
        return false;
    }

    /**
     * ¿Existe y está activo? Los no opcionales lo están siempre; los opcionales, si están en
     * modules.enabled y lo están también los módulos de los que dependen.
     */
    public function isActive(string $name, int $depth = 0): bool
    {
        $m = $this->manifest($name);
        if ($m === null || $depth > 8 || (isset($m['custom']) && isset($this->failures[(string) $m['custom']]))) {
            return false; // no existe, dependencias en ciclo o módulo de la IA que ha fallado
        }
        if (($m['optional'] ?? false) && !in_array($name, $this->enabled(), true)) {
            return false;
        }
        foreach ($this->requires($name) as $dep) {
            if (!$this->isActive($dep, $depth + 1)) {
                return false;
            }
        }
        return true;
    }

    /** @return array<string, mixed>|null manifiesto del módulo */
    public function manifest(string $name): ?array
    {
        foreach ($this->modules as $m) {
            if ($m['name'] === $name) {
                return $m;
            }
        }
        return null;
    }

    /** @return list<string> módulos de los que depende */
    public function requires(string $name): array
    {
        $req = $this->manifest($name)['requires'] ?? [];
        return is_array($req) ? array_values(array_filter($req, 'is_string')) : [];
    }

    /** @return list<string> */
    private function enabled(): array
    {
        if ($this->enabled === null) {
            try {
                $this->enabled = $this->enabledResolver !== null ? array_values(array_filter(($this->enabledResolver)(), 'is_string')) : [];
            } catch (\Throwable) {
                $this->enabled = []; // sin BD (Wizard, CLI antes de instalar): solo los fijos
            }
        }
        return $this->enabled;
    }

    /** @return list<array<string, mixed>> módulos activos */
    public function active(): array
    {
        return array_values(array_filter($this->modules, fn (array $m): bool => $this->isActive((string) $m['name'])));
    }

    /**
     * Manifiestos de las carpetas de modules/ que tienen module.php, ordenados por nombre, más los
     * de la IA ya verificados (CustomModules::load()).
     *
     * @param array{modules: list<array<string, mixed>>, failures: array<string, string>}|null $custom
     */
    public static function load(string $dir, ?array $custom = null): self
    {
        $modules = [];
        foreach (glob($dir . '/*/module.php') ?: [] as $file) {
            $manifest = (static fn (string $f): mixed => require $f)($file);
            if (!is_array($manifest) || !is_string($manifest['name'] ?? null) || !preg_match('/^[a-z][a-z0-9_]{1,31}$/', $manifest['name'])) {
                throw new \RuntimeException('Manifiesto de módulo no válido: ' . basename(dirname($file)));
            }
            $modules[$manifest['name']] = $manifest;
        }
        foreach ($custom['modules'] ?? [] as $m) {
            $modules[$m['name']] ??= $m;
        }
        ksort($modules);
        return new self(array_values($modules), $custom['failures'] ?? []);
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->modules;
    }

    public function registerServices(Container $c): void
    {
        foreach ($this->modules as $m) {
            if (isset($m['services'])) {
                $m['services']($c);
            }
        }
    }

    /** @param list<class-string> $adminMiddleware middlewares del panel (sesión obligatoria) */
    /**
     * Rutas de los módulos activos. Las públicas reciben también el contenedor (para rutas que
     * dependen de ajustes, como los nombres traducidos de la tienda, v2 C8b).
     */
    public function registerRoutes(Router $router, array $adminMiddleware, ?Container $c = null): void
    {
        foreach ($this->active() as $m) {
            if (isset($m['custom'])) {
                $this->registerCustomRoutes($router, $m, $adminMiddleware);
                continue;
            }
            if (isset($m['admin'])) {
                $router->group('/admin', $m['admin'], $adminMiddleware);
            }
            if (isset($m['public'])) {
                $m['public']($router, $c);
            }
        }
    }

    /** @return list<array{label: string, path: string, permission: string, ready: bool, icon: string}> */
    public function nav(): array
    {
        $out = [];
        foreach ($this->active() as $m) {
            foreach ($m['nav'] ?? [] as $item) {
                $out[] = $item + ['ready' => true, 'icon' => '▪'];
            }
        }
        return $out;
    }

    /** @return array<string, array{0: string, 1: string, 2: list<string>}> permiso => [módulo, descripción, roles] */
    public function permissions(): array
    {
        $out = [];
        foreach ($this->modules as $m) {
            foreach ($m['permissions'] ?? [] as $name => [$description, $roles]) {
                $out[$name] = [$m['name'], $description, $roles];
            }
        }
        return $out;
    }

    /**
     * Usos de IA que declaran los módulos activos (ADR-0045, IA3): uso => [nombre, descripción].
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public function aiUses(): array
    {
        $out = [];
        foreach ($this->active() as $m) {
            foreach ($m['ai_uses'] ?? [] as $key => $use) {
                if (is_string($key) && preg_match('/^[a-z][a-z0-9_]{1,49}$/', $key) && is_array($use)) {
                    $out[$key] = [t((string) ($use[0] ?? $key)), t((string) ($use[1] ?? ''))];
                }
            }
        }
        return $out;
    }

    /** @return array<string, array{0: string, 1: callable}> comandos de consola de los módulos */
    public function commands(): array
    {
        $out = [];
        foreach ($this->active() as $m) {
            foreach ($m['commands'] ?? [] as $name => $command) {
                $out[$name] = $command;
            }
        }
        return $out;
    }

    /** @return array<string, array{0: string, 1: int, 2: callable}> tareas periódicas de los módulos */
    public function tasks(): array
    {
        $out = [];
        foreach ($this->active() as $m) {
            foreach ($m['tasks'] ?? [] as $name => $task) {
                $out[$name] = $task;
            }
        }
        return $out;
    }

    /**
     * Rutas de un módulo de la IA: primero en un router aparte; se copian solo si todas cumplen.
     *
     * @param array<string, mixed> $m
     * @param list<class-string> $adminMiddleware
     */
    private function registerCustomRoutes(Router $router, array $m, array $adminMiddleware): void
    {
        $module = (string) $m['custom'];
        try {
            $scratch = new Router();
            if ($m['admin'] instanceof \Closure) {
                $scratch->group('/admin', $m['admin'], $adminMiddleware);
            }
            $adminCount = count($scratch->routes());
            if ($m['public'] instanceof \Closure) {
                ($m['public'])($scratch);
            }
            foreach ($scratch->routes() as $i => $route) {
                $problem = \Kalyx\Domain\Agent\Developer\Runtime\CustomModules::routeProblem($route, $i < $adminCount, $m, $adminMiddleware);
                if ($problem !== null) {
                    throw new \RuntimeException($problem);
                }
            }
        } catch (\Throwable $e) {
            $this->failures[$module] = mb_substr($e->getMessage(), 0, 300);
            return;
        }
        foreach ($scratch->routes() as $route) {
            $copy = $router->add($route->methods, $route->pattern, $route->handler);
            if ($route->getMiddleware() !== []) {
                $copy->middleware(...$route->getMiddleware());
            }
            if ($route->getPermission() !== null) {
                $copy->can($route->getPermission());
            }
        }
    }

    /** @return list<object> widgets que aportan los módulos al editor */
    public function widgets(Container $c): array
    {
        $out = [];
        foreach ($this->active() as $m) {
            if (isset($m['custom'])) {
                // Widgets de la IA: clases propias, con nombre custom_{nombre}_…; si uno falla, se omite.
                foreach ($m['custom_widgets'] ?? [] as $class) {
                    try {
                        $w = $c->get($class);
                        if ($w instanceof \Kalyx\Domain\Layout\Widget\WidgetInterface && str_starts_with($w->name(), $m['name'] . '_')) {
                            $out[] = $w;
                        }
                    } catch (\Throwable $e) {
                        $this->failures[(string) $m['custom']] ??= mb_substr($e->getMessage(), 0, 300);
                    }
                }
                continue;
            }
            if (isset($m['widgets'])) {
                array_push($out, ...$m['widgets']($c));
            }
        }
        return $out;
    }
}
