<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\Staff\StaffService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Staff\StaffRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\Staff\StaffMapper;
use AutoWashManager\Infrastructure\Persistence\Staff\WpdbStaffRepository;
use wpdb;

/**
 * Wires the Staff module: persistence and the application service.
 *
 * Mirrors ServiceCatalogProvider, which mirrors VehicleProvider — the shape every
 * single-table aggregate uses. Note what is deliberately ABSENT compared with
 * BookingProvider: the repository receives no TransactionInterface, because a
 * staff record is one row and its write is already atomic. Only Booking needs a
 * transaction inside the repository, because a booking spans two tables.
 *
 * The application service does take the transaction contract: it bounds the write
 * so recorded events are released only after the commit (ADR-010), and its
 * reorder use case writes several roster members inside one boundary.
 *
 * Every collaborator is resolved from the container through a contract. This
 * provider is the one place permitted to name a concrete class
 * (ARCHITECTURE.md §8.4), which is exactly what lets every other file depend on
 * interfaces alone. No service locator, no static access, no global state.
 *
 * No WordPress event bridge is registered, and none is needed: the
 * EventDispatcher mirrors EVERY domain event to `awm_{event_name}` generically,
 * so the four Staff events already surface as `awm_staff_created` and siblings
 * without a line of module-specific code (ADR-010).
 */
final class StaffProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            StaffMapper::class,
            static fn (): StaffMapper => new StaffMapper()
        );

        $container->singleton(
            WpdbStaffRepository::class,
            static fn (Container $c): WpdbStaffRepository => new WpdbStaffRepository(
                $c->get(wpdb::class),
                $c->get(LoggerInterface::class),
                $c->get(StaffMapper::class),
                $c->get(EventDispatcherInterface::class)
            )
        );

        $container->alias(StaffRepositoryInterface::class, WpdbStaffRepository::class);

        $container->singleton(
            StaffService::class,
            static fn (Container $c): StaffService => new StaffService(
                $c->get(StaffRepositoryInterface::class),
                $c->get(BranchRepositoryInterface::class),
                $c->get(TransactionInterface::class)
            )
        );
    }
}
