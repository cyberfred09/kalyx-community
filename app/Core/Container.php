<?php
declare(strict_types=1);

namespace Kalyx\Core;

use Kalyx\Core\Support\ContainerException;
use ReflectionClass;
use ReflectionNamedType;

defined('KALYX_ENTRY') || exit;

/**
 * Contenedor de inyección de dependencias con auto-wiring por reflexión.
 *
 * - get():  resuelve y comparte la instancia (singleton por contenedor).
 * - make(): construye siempre una instancia nueva (acciones, objetos con estado).
 */
final class Container
{
    /** @var array<string, callable(Container): mixed> */
    private array $factories = [];
    /** @var array<string, bool> */
    private array $sharedFactories = [];
    /** @var array<string, mixed> */
    private array $instances = [];
    /** @var array<string, true> */
    private array $resolving = [];

    /** @param callable(Container): mixed $factory */
    public function set(string $id, callable $factory, bool $shared = true): void
    {
        unset($this->instances[$id]);
        $this->factories[$id] = $factory;
        $this->sharedFactories[$id] = $shared;
    }

    public function instance(string $id, mixed $value): void
    {
        $this->instances[$id] = $value;
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->instances)
            || isset($this->factories[$id])
            || class_exists($id);
    }

    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }
        if (isset($this->factories[$id])) {
            $value = $this->guard($id, fn () => ($this->factories[$id])($this));
            if ($this->sharedFactories[$id]) {
                $this->instances[$id] = $value;
            }
            return $value;
        }
        return $this->instances[$id] = $this->build($id);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public function make(string $class): object
    {
        if (isset($this->factories[$class])) {
            return $this->guard($class, fn () => ($this->factories[$class])($this));
        }
        return $this->build($class);
    }

    private function build(string $class): object
    {
        if (!class_exists($class)) {
            throw new ContainerException("No se puede resolver '{$class}': no existe ni tiene factoría registrada.");
        }
        return $this->guard($class, function () use ($class): object {
            $reflection = new ReflectionClass($class);
            if (!$reflection->isInstantiable()) {
                throw new ContainerException("La clase '{$class}' no es instanciable.");
            }
            $constructor = $reflection->getConstructor();
            if ($constructor === null) {
                return new $class();
            }
            $arguments = [];
            foreach ($constructor->getParameters() as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                    // Dependencia opcional (?Clase) cuya clase no está en este paquete (edición
                    // Community, ADR-0059): llega null y quien la recibe se apaga, aunque haya fábrica registrada.
                    $arguments[] = $type->allowsNull() && !class_exists($type->getName()) && !interface_exists($type->getName())
                        ? null : $this->get($type->getName());
                } elseif ($parameter->isDefaultValueAvailable()) {
                    $arguments[] = $parameter->getDefaultValue();
                } elseif ($parameter->allowsNull()) {
                    $arguments[] = null;
                } else {
                    throw new ContainerException(
                        "No se puede resolver el parámetro \${$parameter->getName()} de '{$class}'."
                    );
                }
            }
            return $reflection->newInstanceArgs($arguments);
        });
    }

    /**
     * Detecta dependencias circulares durante la resolución.
     *
     * @template R
     * @param callable(): R $resolver
     * @return R
     */
    private function guard(string $id, callable $resolver): mixed
    {
        if (isset($this->resolving[$id])) {
            $chain = implode(' -> ', array_keys($this->resolving)) . " -> {$id}";
            throw new ContainerException("Dependencia circular detectada: {$chain}");
        }
        $this->resolving[$id] = true;
        try {
            return $resolver();
        } finally {
            unset($this->resolving[$id]);
        }
    }
}
