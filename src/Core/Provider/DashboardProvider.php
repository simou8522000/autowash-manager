<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\Booking\BookingService;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Application\Dashboard\DashboardService;
use AutoWashManager\Application\ServiceCatalog\ServiceCatalogService;
use AutoWashManager\Application\Staff\StaffService;
use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Application\WashBay\WashBayService;
use AutoWashManager\Core\Container\Container;

/**
 * Wires the Dashboard module's application service.
 *
 * There is no persistence to register: the Dashboard owns no aggregate, no table
 * and no repository. DashboardService is pure read-only orchestration over the
 * other modules' application services, so this provider only composes it from
 * services those modules' providers have already bound — which is why it is
 * registered after them in Plugin::PROVIDERS.
 *
 * It is a distinct provider rather than a binding tucked into AdminProvider so
 * that DashboardService stays where it belongs — an Application service registered
 * beside every other Application service — while AdminProvider stays purely
 * Presentation.
 */
final class DashboardProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            DashboardService::class,
            static fn (Container $c): DashboardService => new DashboardService(
                $c->get(BookingService::class),
                $c->get(CustomerService::class),
                $c->get(VehicleService::class),
                $c->get(ServiceCatalogService::class),
                $c->get(StaffService::class),
                $c->get(WashBayService::class)
            )
        );
    }
}
