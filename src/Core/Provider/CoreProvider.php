<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Provider;

use AutoWash\Manager\Core\Container\Container;
use AutoWash\Manager\Core\Event\DeferringEventDispatcher;
use AutoWash\Manager\Core\Event\EventDispatcher;
use AutoWash\Manager\Core\Event\EventDispatcherInterface;
use AutoWash\Manager\Core\Hook\HookLoader;
use AutoWash\Manager\Core\Logging\LoggerInterface;

/**
 * Wires the hook loader and the event dispatcher.
 *
 * Note the dispatcher arrangement. EventDispatcherInterface resolves to the
 * DEFERRING dispatcher, not the plain one. That is deliberate and is what makes
 * ADR-010's post-commit guarantee structural: an application service that
 * dispatches an event inside a transaction cannot accidentally reach the
 * immediate dispatcher, because the immediate dispatcher is not what the
 * interface points at. A developer would have to request the concrete
 * EventDispatcher by name to bypass the safeguard.
 */
final class CoreProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(HookLoader::class, static fn (): HookLoader => new HookLoader());

        // The inner, immediate dispatcher.
        $container->singleton(
            EventDispatcher::class,
            static fn (Container $c): EventDispatcher => new EventDispatcher(
                $c->get(LoggerInterface::class)
            )
        );

        // The decorator that buffers until commit.
        $container->singleton(
            DeferringEventDispatcher::class,
            static fn (Container $c): DeferringEventDispatcher => new DeferringEventDispatcher(
                $c->get(EventDispatcher::class)
            )
        );

        // Consumers get the safe one.
        $container->alias(EventDispatcherInterface::class, DeferringEventDispatcher::class);
    }
}
