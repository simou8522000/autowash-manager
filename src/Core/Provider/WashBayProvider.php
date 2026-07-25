<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\WashBay\WashBayService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\WashBay\WashBayRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\WashBay\WashBayMapper;
use AutoWashManager\Infrastructure\Persistence\WashBay\WpdbWashBayRepository;
use wpdb;

/**
 * Wires the Wash Bay module: persistence and the application service.
 *
 * Mirrors StaffProvider, which mirrors ServiceCatalogProvider and VehicleProvider
 * — the shape every single-table aggregate uses. Note what is deliberately ABSENT
 * compared with BookingProvider: the repository receives no TransactionInterface,
 * because a bay is one row and its write is already atomic. Only Booking needs a
 * transaction inside the repository, because a booking spans two tables.
 *
 * The application service does take the transaction contract: it bounds the write
 * so recorded events are released only after the commit (ADR-010), and its
 * reorder use case writes several bays inside one boundary.
 *
 * Every collaborator is resolved from the container through a contract. This
 * provider is the one place permitted to name a concrete class
 * (ARCHITECTURE.md §8.4), which is exactly what lets every other file depend on
 * interfaces alone. No service locator, no static access, no global state.
 *
 * No WordPress event bridge is registered, and none is needed: the
 * EventDispatcher mirrors EVERY domain event to `awm_{event_name}` generically,
 * so the four Wash Bay events already surface as `awm_wash_bay_created` and
 * siblings without a line of module-specific code (ADR-010).
 *
 * NOTHING SCHEDULING-RELATED IS BOUND HERE, and there is no seam left open for
 * it. Where ServiceCatalogProvider registers BookingLineAssembler because the
 * catalogue genuinely feeds booking lines, this module has no counterpart:
 * nothing assigns work to a bay yet. When that module arrives it brings its own
 * provider rather than extending this one.
 */
final class WashBayProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            WashBayMapper::class,
            static fn (): WashBayMapper => new WashBayMapper()
        );

        $container->singleton(
            WpdbWashBayRepository::class,
            static fn (Container $c): WpdbWashBayRepository => new WpdbWashBayRepository(
                $c->get(wpdb::class),
                $c->get(LoggerInterface::class),
                $c->get(WashBayMapper::class),
                $c->get(EventDispatcherInterface::class)
            )
        );

        $container->alias(WashBayRepositoryInterface::class, WpdbWashBayRepository::class);

        $container->singleton(
            WashBayService::class,
            static fn (Container $c): WashBayService => new WashBayService(
                $c->get(WashBayRepositoryInterface::class),
                $c->get(BranchRepositoryInterface::class),
                $c->get(TransactionInterface::class)
            )
        );
    }
}
