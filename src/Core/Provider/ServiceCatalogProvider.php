<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\ServiceCatalog\BookingLineAssembler;
use AutoWashManager\Application\ServiceCatalog\ServiceCatalogService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\ServiceCatalog\ServiceRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\ServiceCatalog\ServiceMapper;
use AutoWashManager\Infrastructure\Persistence\ServiceCatalog\WpdbServiceRepository;
use wpdb;

/**
 * Wires the Service Catalog: persistence and the application service.
 *
 * Mirrors VehicleProvider, which is the closest match — a single-table
 * aggregate. Note what is deliberately ABSENT compared with BookingProvider:
 * the repository receives no TransactionInterface, because a service is one row
 * and its write is already atomic. Only Booking needs a transaction inside the
 * repository, because a booking spans two tables.
 *
 * The application service does take the transaction contract: it bounds the
 * write so recorded events are released only after the commit (ADR-010), and its
 * reorder use case writes several services inside one boundary.
 *
 * Every collaborator is resolved from the container through a contract. This
 * provider is the one place permitted to name a concrete class
 * (ARCHITECTURE.md §8.4), which is exactly what lets every other file depend on
 * interfaces alone. No service locator, no static access, no global state.
 *
 * No WordPress event bridge is registered, and none is needed: the
 * EventDispatcher mirrors EVERY domain event to `awm_{event_name}` generically,
 * so the five Service events already surface as `awm_service_created` and
 * siblings without a line of module-specific code (ADR-010).
 */
final class ServiceCatalogProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            ServiceMapper::class,
            static fn (): ServiceMapper => new ServiceMapper()
        );

        $container->singleton(
            WpdbServiceRepository::class,
            static fn (Container $c): WpdbServiceRepository => new WpdbServiceRepository(
                $c->get(wpdb::class),
                $c->get(LoggerInterface::class),
                $c->get(ServiceMapper::class),
                $c->get(EventDispatcherInterface::class)
            )
        );

        $container->alias(ServiceRepositoryInterface::class, WpdbServiceRepository::class);

        $container->singleton(
            ServiceCatalogService::class,
            static fn (Container $c): ServiceCatalogService => new ServiceCatalogService(
                $c->get(ServiceRepositoryInterface::class),
                $c->get(BranchRepositoryInterface::class),
                $c->get(TransactionInterface::class)
            )
        );

        // The one seam between this module and Booking. It reads the catalogue
        // and returns Domain\Booking\BookingLine snapshots, so neither aggregate
        // ever references the other. Deliberately bound here rather than in
        // BookingProvider: Booking is frozen and knows nothing of the catalogue.
        $container->singleton(
            BookingLineAssembler::class,
            static fn (Container $c): BookingLineAssembler => new BookingLineAssembler(
                $c->get(ServiceRepositoryInterface::class)
            )
        );
    }
}
