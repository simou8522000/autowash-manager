<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Container;

/**
 * Raised when no binding is registered for the requested identifier.
 *
 * In practice this almost always means a service provider forgot to register a
 * binding, or a provider was omitted from the provider list in Plugin.
 */
final class ServiceNotFoundException extends ContainerException
{
    public static function forIdentifier(string $id): self
    {
        return new self(
            sprintf(
                'No binding registered for service "%s". '
                . 'Check that the relevant service provider is listed in %s and that its register() method binds this identifier.',
                $id,
                'AutoWash\Manager\Core\Plugin::PROVIDERS'
            )
        );
    }
}
