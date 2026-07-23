<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Domain\Vehicle\VehicleRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\Vehicle\VehicleMapper;
use AutoWashManager\Infrastructure\Persistence\Vehicle\WpdbVehicleRepository;
use wpdb;

/**
 * Wires the Vehicle domain's persistence and its application service.
 *
 * Mirrors CustomerProvider, and additionally binds the VehicleService — the
 * first application-layer use case. The service depends only on Domain contracts
 * (vehicle and customer repositories) and the Core transaction contract; the
 * container supplies the concrete implementations.
 */
final class VehicleProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            VehicleMapper::class,
            static fn (): VehicleMapper => new VehicleMapper()
        );

        $container->singleton(
            WpdbVehicleRepository::class,
            static fn (Container $c): WpdbVehicleRepository => new WpdbVehicleRepository(
                $c->get(wpdb::class),
                $c->get(LoggerInterface::class),
                $c->get(VehicleMapper::class),
                $c->get(EventDispatcherInterface::class)
            )
        );

        $container->alias(VehicleRepositoryInterface::class, WpdbVehicleRepository::class);

        $container->singleton(
            VehicleService::class,
            static fn (Container $c): VehicleService => new VehicleService(
                $c->get(VehicleRepositoryInterface::class),
                $c->get(CustomerRepositoryInterface::class),
                $c->get(TransactionInterface::class)
            )
        );
    }
}
