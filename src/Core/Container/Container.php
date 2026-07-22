<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Container;

use Throwable;

/**
 * Lightweight dependency injection container.
 *
 * Supports four binding kinds, which between them cover every case this plugin
 * has: transient factories, shared singletons, pre-built instances, and
 * interface-to-implementation aliases.
 *
 * Deliberately omitted (ADR-003): reflection autowiring, container compilation,
 * contextual bindings, and attribute configuration. Those features solve
 * problems a booking plugin does not have, and every line of framework we do not
 * ship is a line we do not have to scope, secure and maintain for years.
 *
 * All bindings are lazy. A binding is a closure, invoked only on first
 * resolution, so registering fifty services costs fifty closures rather than
 * fifty object graphs. This is what keeps time-to-first-byte flat as the plugin
 * grows (ARCHITECTURE.md §16.3).
 *
 * IMPORTANT — this class must not be injected into application code. Passing the
 * container into a class and calling get() inside a method is the service
 * locator anti-pattern: it hides dependencies and defeats the entire
 * arrangement. The container is referenced only by service providers and the
 * bootstrap, which together form the composition root (ARCHITECTURE.md §8.4).
 */
final class Container implements ContainerInterface
{
    /**
     * Factory closures keyed by service identifier.
     *
     * Typed against the concrete Container rather than ContainerInterface,
     * because resolution passes `$this`. Declaring the parameter as the
     * interface would be unsound: a closure accepting the narrower concrete type
     * is not substitutable for one accepting the wider interface.
     *
     * @var array<string, \Closure(Container): mixed>
     */
    private array $bindings = [];

    /**
     * Identifiers that must resolve to a single shared instance.
     *
     * @var array<string, true>
     */
    private array $shared = [];

    /**
     * Resolved shared instances, and any directly registered instances.
     *
     * @var array<string, mixed>
     */
    private array $instances = [];

    /**
     * Alias map: requested identifier => target identifier.
     *
     * @var array<string, string>
     */
    private array $aliases = [];

    /**
     * Identifiers currently mid-resolution, used for cycle detection.
     *
     * @var array<string, true>
     */
    private array $resolving = [];

    /**
     * Registers a factory that produces a new instance on every resolution.
     *
     * @param string                     $id      Service identifier.
     * @param \Closure(Container): mixed $factory Resolution closure.
     */
    public function bind(string $id, \Closure $factory): void
    {
        unset($this->instances[$id], $this->shared[$id]);

        $this->bindings[$id] = $factory;
    }

    /**
     * Registers a factory whose result is created once and reused thereafter.
     *
     * @param string                     $id      Service identifier.
     * @param \Closure(Container): mixed $factory Resolution closure.
     */
    public function singleton(string $id, \Closure $factory): void
    {
        unset($this->instances[$id]);

        $this->bindings[$id] = $factory;
        $this->shared[$id]   = true;
    }

    /**
     * Registers an already-constructed object.
     *
     * Used for objects the container cannot build, such as WordPress globals.
     */
    public function instance(string $id, mixed $instance): void
    {
        $this->instances[$id] = $instance;
        $this->shared[$id]    = true;
    }

    /**
     * Points one identifier at another.
     *
     * This is the mechanism of Dependency Inversion in this codebase: an
     * interface identifier is aliased to its concrete implementation, so
     * consumers depend on the abstraction while the container supplies the
     * concrete type.
     *
     * @param string $alias  Usually an interface name.
     * @param string $target Usually a concrete class name.
     */
    public function alias(string $alias, string $target): void
    {
        if ($alias === $target) {
            throw new ContainerException(
                sprintf('Cannot alias identifier "%s" to itself.', $alias)
            );
        }

        $this->aliases[$alias] = $target;
    }

    public function has(string $id): bool
    {
        $id = $this->resolveAlias($id);

        return isset($this->bindings[$id]) || isset($this->instances[$id]);
    }

    public function get(string $id): mixed
    {
        $resolvedId = $this->resolveAlias($id);

        if (isset($this->instances[$resolvedId])) {
            return $this->instances[$resolvedId];
        }

        if (!isset($this->bindings[$resolvedId])) {
            throw ServiceNotFoundException::forIdentifier($id);
        }

        if (isset($this->resolving[$resolvedId])) {
            throw ContainerException::circularDependency(
                array_keys($this->resolving),
                $resolvedId
            );
        }

        $this->resolving[$resolvedId] = true;

        try {
            $instance = ($this->bindings[$resolvedId])($this);
        } catch (ServiceNotFoundException | ContainerException $e) {
            unset($this->resolving[$resolvedId]);
            throw $e;
        } catch (Throwable $e) {
            unset($this->resolving[$resolvedId]);
            throw ContainerException::resolutionFailed($resolvedId, $e);
        }

        unset($this->resolving[$resolvedId]);

        if (isset($this->shared[$resolvedId])) {
            $this->instances[$resolvedId] = $instance;
        }

        return $instance;
    }

    /**
     * Resolves an alias chain to its final target.
     *
     * Chain depth is bounded to prevent an infinite loop should a cyclic alias
     * ever be registered.
     */
    private function resolveAlias(string $id): string
    {
        $seen = [];

        while (isset($this->aliases[$id])) {
            if (isset($seen[$id])) {
                throw ContainerException::circularAlias($id);
            }

            $seen[$id] = true;
            $id        = $this->aliases[$id];
        }

        return $id;
    }

    /**
     * Returns every registered identifier.
     *
     * Intended for the diagnostics screen and for tests. Not part of the
     * container contract.
     *
     * @return list<string>
     */
    public function registeredIds(): array
    {
        return array_values(
            array_unique(
                array_merge(
                    array_keys($this->bindings),
                    array_keys($this->instances),
                    array_keys($this->aliases)
                )
            )
        );
    }
}
