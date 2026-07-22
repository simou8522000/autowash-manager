<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Provider;

use AutoWash\Manager\Core\Container\Container;

/**
 * Contract for a module's container wiring.
 *
 * Providers execute in two strictly separated phases, and the separation is the
 * entire point of the pattern:
 *
 *   register()  Binds definitions into the container. Runs for EVERY provider
 *               before any provider is booted. Must not resolve services and
 *               must not touch WordPress.
 *
 *   boot()      Resolves services, attaches hook subscribers, performs startup
 *               work. Runs only once every provider has registered, so a
 *               provider may safely depend on any other provider's bindings.
 *
 * Without this split, provider declaration order would silently determine
 * correctness — a class of bug that is painful to diagnose and trivial to avoid.
 *
 * @see \AutoWash\Manager\Core\Plugin
 */
interface ServiceProviderInterface
{
    /**
     * Registers bindings. Must not resolve anything from the container.
     */
    public function register(Container $container): void;

    /**
     * Performs startup work once all providers have registered.
     */
    public function boot(Container $container): void;

    /**
     * Whether this provider should participate in the current request.
     *
     * Returning false skips both register() and boot(), which is how the plugin
     * avoids constructing admin services on frontend requests, REST controllers
     * outside REST requests, and Elementor widgets when Elementor is inactive
     * (ARCHITECTURE.md §16.3).
     */
    public function isEnabled(): bool;
}
