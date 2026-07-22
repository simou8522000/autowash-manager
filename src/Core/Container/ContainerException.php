<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Container;

use RuntimeException;
use Throwable;

/**
 * Raised when a binding exists but cannot be resolved.
 *
 * Distinct from ServiceNotFoundException, which means no binding was registered
 * at all. The distinction matters during debugging: a missing binding is a
 * wiring mistake in a service provider, whereas a resolution failure is a fault
 * inside the service being constructed.
 */
class ContainerException extends RuntimeException
{
    /**
     * @param list<string> $stack      Identifiers currently mid-resolution.
     * @param string       $identifier The identifier that closed the cycle.
     */
    public static function circularDependency(array $stack, string $identifier): self
    {
        return new self(
            sprintf(
                'Circular dependency detected while resolving "%s". Resolution path: %s -> %s.',
                $identifier,
                implode(' -> ', $stack),
                $identifier
            )
        );
    }

    public static function circularAlias(string $identifier): self
    {
        return new self(
            sprintf('Circular alias chain detected for identifier "%s".', $identifier)
        );
    }

    public static function resolutionFailed(string $identifier, Throwable $previous): self
    {
        return new self(
            sprintf(
                'Failed to resolve service "%s": %s',
                $identifier,
                $previous->getMessage()
            ),
            0,
            $previous
        );
    }
}
