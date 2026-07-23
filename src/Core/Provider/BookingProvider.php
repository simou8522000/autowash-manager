<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\Booking\BookingService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Booking\BookingReferenceGeneratorInterface;
use AutoWashManager\Domain\Booking\BookingRepositoryInterface;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Domain\Vehicle\VehicleRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\Booking\BookingMapper;
use AutoWashManager\Infrastructure\Persistence\Booking\SequentialBookingReferenceGenerator;
use AutoWashManager\Infrastructure\Persistence\Booking\WpdbBookingRepository;
use wpdb;

/**
 * Wires the Booking module: persistence, reference generation, and the
 * application service.
 *
 * Mirrors VehicleProvider, with two additions specific to this module:
 *
 *   - the repository also receives the TransactionInterface, because a booking
 *     spans two tables and must be written atomically;
 *   - the reference generator is bound behind its Domain contract, so nothing
 *     outside this provider knows which generation strategy is in use.
 *
 * Every collaborator is resolved from the container through a contract. No
 * service locator, no static access, no global state: this provider is the one
 * place permitted to name a concrete class (ARCHITECTURE.md §8.4), which is
 * exactly what lets every other file depend on interfaces alone.
 *
 * No WordPress event bridge is registered here, and none is needed: the
 * EventDispatcher mirrors EVERY domain event to `awm_{event_name}` generically,
 * so the seven Booking events already surface as `awm_booking_created` and
 * siblings without a line of module-specific code (ADR-010).
 */
final class BookingProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            BookingMapper::class,
            static fn (): BookingMapper => new BookingMapper()
        );

        $container->singleton(
            WpdbBookingRepository::class,
            static fn (Container $c): WpdbBookingRepository => new WpdbBookingRepository(
                $c->get(wpdb::class),
                $c->get(LoggerInterface::class),
                $c->get(BookingMapper::class),
                $c->get(EventDispatcherInterface::class),
                $c->get(TransactionInterface::class)
            )
        );

        $container->alias(BookingRepositoryInterface::class, WpdbBookingRepository::class);

        // The generator depends on the repository contract only — it uses the
        // cheap referenceExists() probe, never an aggregate load.
        $container->singleton(
            SequentialBookingReferenceGenerator::class,
            static fn (Container $c): SequentialBookingReferenceGenerator
                => new SequentialBookingReferenceGenerator(
                    $c->get(BookingRepositoryInterface::class)
                )
        );

        $container->alias(
            BookingReferenceGeneratorInterface::class,
            SequentialBookingReferenceGenerator::class
        );

        $container->singleton(
            BookingService::class,
            static fn (Container $c): BookingService => new BookingService(
                $c->get(BookingRepositoryInterface::class),
                $c->get(BranchRepositoryInterface::class),
                $c->get(CustomerRepositoryInterface::class),
                $c->get(VehicleRepositoryInterface::class),
                $c->get(BookingReferenceGeneratorInterface::class),
                $c->get(TransactionInterface::class)
            )
        );
    }
}
