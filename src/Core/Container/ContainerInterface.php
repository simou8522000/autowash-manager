<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Container;

/**
 * Dependency injection container contract.
 *
 * This interface is structurally identical to PSR-11's ContainerInterface but is
 * declared locally rather than depending on the `psr/container` package.
 *
 * The reason is ADR-013: WordPress loads every active plugin into a single PHP
 * process with one global class namespace and no dependency resolution. A
 * bundled `psr/container` can therefore collide with a different version shipped
 * by an unrelated plugin. Declaring our own contract removes that risk entirely
 * at zero cost — the signatures match PSR-11 exactly, so adopting the real
 * interface later is a one-line change with no consumer impact.
 *
 * @see \AutoWash\Manager\Core\Container\Container
 */
interface ContainerInterface
{
    /**
     * Resolves a service by its identifier.
     *
     * @param string $id Service identifier — conventionally a fully-qualified
     *                   class or interface name.
     *
     * @throws ServiceNotFoundException When no binding exists for the identifier.
     * @throws ContainerException       When the binding exists but cannot be resolved.
     */
    public function get(string $id): mixed;

    /**
     * Reports whether the container can resolve the given identifier.
     *
     * A true return guarantees only that a binding exists, not that resolution
     * will succeed.
     */
    public function has(string $id): bool;
}
