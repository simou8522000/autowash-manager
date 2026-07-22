<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Provider;

use AutoWash\Manager\Core\Container\Container;
use AutoWash\Manager\Core\Hook\HookLoader;
use AutoWash\Manager\Core\Hook\SubscriberInterface;

/**
 * Convenience base for service providers.
 *
 * Supplies no-op defaults so a provider only implements the phase it actually
 * uses, plus a helper for registering hook subscribers.
 */
abstract class AbstractServiceProvider implements ServiceProviderInterface
{
    public function register(Container $container): void
    {
        // Intentionally empty — providers override as needed.
    }

    public function boot(Container $container): void
    {
        // Intentionally empty — providers override as needed.
    }

    /**
     * Providers participate in every request unless they say otherwise.
     */
    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * Resolves subscriber classes from the container and registers their hooks.
     *
     * Subscribers are resolved lazily here rather than in register(), because
     * resolution during the registration phase would violate the two-phase
     * contract described in ServiceProviderInterface.
     *
     * @param list<class-string<SubscriberInterface>> $subscribers
     */
    protected function registerSubscribers(Container $container, array $subscribers): void
    {
        /** @var HookLoader $loader */
        $loader = $container->get(HookLoader::class);

        foreach ($subscribers as $subscriberClass) {
            /** @var SubscriberInterface $subscriber */
            $subscriber = $container->get($subscriberClass);

            $loader->register($subscriber);
        }
    }
}
