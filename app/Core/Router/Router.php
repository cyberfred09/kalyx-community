<?php
declare(strict_types=1);

namespace Kalyx\Core\Router;

use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\MiddlewareInterface;

defined('KALYX_ENTRY') || exit;

/**
 * Router HTTP con compilación de expresiones regulares.
 *
 * Todas las rutas de un método se combinan en un único patrón por bloque
 * ("(?|ruta1(*MARK:0)|ruta2(*MARK:1)...)"), de modo que resolver una petición
 * cuesta un preg_match por bloque en lugar de uno por ruta.
 *
 * Sintaxis: /pages/{id:\d+}/edit  ·  /blog/{slug}   (por defecto: [^/]+)
 * Las expresiones de parámetro no pueden contener grupos de captura propios.
 */
final class Router
{
    private const CHUNK_SIZE = 40;
    private const PARAM_PATTERN = '~\{([A-Za-z_][A-Za-z0-9_]*)(?::((?:[^{}]+|\{[^{}]*\})+))?\}~';

    /** @var list<Route> */
    private array $routes = [];
    /** @var array<string, Route> */
    private array $named = [];
    /** @var array<string, list<string>>|null método => patrones compilados */
    private ?array $compiled = null;
    private string $groupPrefix = '';
    /** @var list<class-string<MiddlewareInterface>> */
    private array $groupMiddleware = [];

    public function get(string $pattern, mixed $handler, ?string $name = null): Route
    {
        return $this->add(['GET'], $pattern, $handler, $name);
    }

    public function post(string $pattern, mixed $handler, ?string $name = null): Route
    {
        return $this->add(['POST'], $pattern, $handler, $name);
    }

    public function put(string $pattern, mixed $handler, ?string $name = null): Route
    {
        return $this->add(['PUT'], $pattern, $handler, $name);
    }

    public function patch(string $pattern, mixed $handler, ?string $name = null): Route
    {
        return $this->add(['PATCH'], $pattern, $handler, $name);
    }

    public function delete(string $pattern, mixed $handler, ?string $name = null): Route
    {
        return $this->add(['DELETE'], $pattern, $handler, $name);
    }

    /**
     * Agrupa rutas bajo un prefijo y middlewares comunes.
     *
     * @param callable(Router): void $callback
     * @param list<class-string<MiddlewareInterface>> $middleware
     */
    public function group(string $prefix, callable $callback, array $middleware = []): void
    {
        $previousPrefix = $this->groupPrefix;
        $previousMiddleware = $this->groupMiddleware;
        $this->groupPrefix = $previousPrefix . '/' . trim($prefix, '/');
        $this->groupMiddleware = [...$previousMiddleware, ...$middleware];
        try {
            $callback($this);
        } finally {
            $this->groupPrefix = $previousPrefix;
            $this->groupMiddleware = $previousMiddleware;
        }
    }

    /** @param list<string> $methods */
    public function add(array $methods, string $pattern, mixed $handler, ?string $name = null): Route
    {
        $pattern = '/' . trim(rtrim($this->groupPrefix, '/') . '/' . trim($pattern, '/'), '/');
        [$regex, $paramNames] = $this->compilePattern($pattern);

        if ($name !== null && isset($this->named[$name])) {
            throw new \LogicException("Nombre de ruta duplicado: {$name}");
        }

        $route = new Route(array_map('strtoupper', $methods), $pattern, $handler, $regex, $paramNames, $name);
        if ($this->groupMiddleware !== []) {
            $route->middleware(...$this->groupMiddleware);
        }

        $this->routes[] = $route;
        if ($name !== null) {
            $this->named[$name] = $route;
        }
        $this->compiled = null;
        return $route;
    }

    /**
     * @return array{0: Route, 1: array<string, string>}
     * @throws HttpException 404 / 405
     */
    public function match(string $method, string $path): array
    {
        $method = strtoupper($method);
        $result = $this->matchMethod($method, $path)
            ?? ($method === 'HEAD' ? $this->matchMethod('GET', $path) : null);
        if ($result !== null) {
            return $result;
        }

        $allowed = [];
        foreach (array_keys($this->compiledPatterns()) as $other) {
            if ($other !== $method && $this->matchMethod($other, $path) !== null) {
                $allowed[] = $other;
            }
        }
        if ($allowed !== []) {
            throw new HttpException(405, '', ['Allow' => implode(', ', $allowed)]);
        }
        throw new HttpException(404);
    }

    /**
     * Genera la ruta (relativa al CMS) de una ruta con nombre.
     *
     * @param array<string, string|int> $params
     */
    public function path(string $name, array $params = []): string
    {
        $route = $this->named[$name] ?? throw new \InvalidArgumentException("Ruta desconocida: {$name}");
        return (string) preg_replace_callback(self::PARAM_PATTERN, static function (array $m) use ($params, $name): string {
            if (!array_key_exists($m[1], $params)) {
                throw new \InvalidArgumentException("Falta el parámetro '{$m[1]}' para la ruta '{$name}'.");
            }
            return rawurlencode((string) $params[$m[1]]);
        }, $route->pattern);
    }

    /** @return list<Route> */
    public function routes(): array
    {
        return $this->routes;
    }

    /** @return array{0: Route, 1: array<string, string>}|null */
    private function matchMethod(string $method, string $path): ?array
    {
        foreach ($this->compiledPatterns()[$method] ?? [] as $regex) {
            if (!preg_match($regex, $path, $matches)) {
                continue;
            }
            $route = $this->routes[(int) $matches['MARK']];
            $params = [];
            foreach ($route->paramNames as $i => $paramName) {
                $params[$paramName] = $matches[$i + 1];
            }
            return [$route, $params];
        }
        return null;
    }

    /** @return array<string, list<string>> */
    private function compiledPatterns(): array
    {
        if ($this->compiled !== null) {
            return $this->compiled;
        }
        $byMethod = [];
        foreach ($this->routes as $index => $route) {
            foreach ($route->methods as $method) {
                $byMethod[$method][] = $route->regex . '(*MARK:' . $index . ')';
            }
        }
        $compiled = [];
        foreach ($byMethod as $method => $parts) {
            foreach (array_chunk($parts, self::CHUNK_SIZE) as $chunk) {
                $compiled[$method][] = '~^(?|' . implode('|', $chunk) . ')$~u';
            }
        }
        return $this->compiled = $compiled;
    }

    /** @return array{0: string, 1: list<string>} */
    private function compilePattern(string $pattern): array
    {
        preg_match_all(self::PARAM_PATTERN, $pattern, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $regex = '';
        $names = [];
        $offset = 0;
        foreach ($matches as $match) {
            [$whole, $position] = $match[0];
            $name = $match[1][0];
            $expression = isset($match[2]) && $match[2][1] !== -1 ? $match[2][0] : '[^/]+';

            if (in_array($name, $names, true)) {
                throw new \LogicException("Parámetro duplicado '{$name}' en la ruta {$pattern}");
            }
            if (preg_match('~(?<!\\\\)\((?!\?)~', $expression)) {
                throw new \LogicException("La expresión del parámetro '{$name}' no puede contener grupos de captura: usa (?:...)");
            }
            if (@preg_match('~' . $expression . '~u', '') === false) {
                throw new \LogicException("Expresión inválida para el parámetro '{$name}' en la ruta {$pattern}");
            }

            $regex .= preg_quote(substr($pattern, $offset, $position - $offset), '~') . '(' . $expression . ')';
            $names[] = $name;
            $offset = $position + strlen($whole);
        }
        $regex .= preg_quote(substr($pattern, $offset), '~');

        return [$regex, $names];
    }
}
