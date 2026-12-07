<?php
declare(strict_types=1);

namespace Kalyx\Core\Router;

use Kalyx\Core\Http\MiddlewareInterface;

defined('KALYX_ENTRY') || exit;

/**
 * Definición de una ruta. Handler admitido:
 *   - class-string de una Action invocable (ADR): __invoke(Request): Response
 *   - [class-string, 'metodo']
 *   - Closure(Request): Response
 */
final class Route
{
    /** @var list<class-string<MiddlewareInterface>> */
    private array $middleware = [];
    private ?string $permission = null;
    private bool $sessionCsrf = true;
    /** @var array<string, mixed> */
    private array $options = [];

    /**
     * @param list<string> $methods
     * @param list<string> $paramNames
     */
    public function __construct(
        public readonly array $methods,
        public readonly string $pattern,
        public readonly mixed $handler,
        public readonly string $regex,
        public readonly array $paramNames,
        public readonly ?string $name = null,
    ) {
    }

    /** @param class-string<MiddlewareInterface> ...$middleware */
    public function middleware(string ...$middleware): self
    {
        array_push($this->middleware, ...$middleware);
        return $this;
    }

    /** Permiso RBAC requerido (p. ej. 'page.edit'). Lo verifica RbacMiddleware. */
    public function can(string $permission): self
    {
        $this->permission = $permission;
        return $this;
    }

    /** @return list<class-string<MiddlewareInterface>> */
    public function getMiddleware(): array
    {
        return $this->middleware;
    }

    /**
     * Ruta pública que valida su propio token firmado (p. ej. el envío de un formulario sin
     * sesión, ADR-0031/0032): CsrfMiddleware no le exige el token de sesión. El controlador
     * está OBLIGADO a verificar su token.
     */
    public function withoutSessionCsrf(): self
    {
        $this->sessionCsrf = false;
        return $this;
    }

    public function requiresSessionCsrf(): bool
    {
        return $this->sessionCsrf;
    }

    /** Dato libre de la ruta (p. ej. el permiso y la descripción de un recurso de la API, v4). */
    public function option(string $key, mixed $value): self
    {
        $this->options[$key] = $value;
        return $this;
    }

    public function getOption(string $key, mixed $default = null): mixed
    {
        return $this->options[$key] ?? $default;
    }

    public function getPermission(): ?string
    {
        return $this->permission;
    }
}
