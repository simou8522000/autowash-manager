<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Domain\Booking\BookingRepositoryInterface;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\CurrencyChangeGuardInterface;
use AutoWashManager\Infrastructure\Persistence\Branch\BookingBackedCurrencyChangeGuard;
use AutoWashManager\Infrastructure\Persistence\Branch\BranchMapper;
use AutoWashManager\Infrastructure\Persistence\Branch\WeeklyScheduleSerializer;
use AutoWashManager\Infrastructure\Persistence\Branch\WpdbBranchRepository;
use wpdb;

/**
 * Wires the Branch domain's persistence.
 *
 * The interface-to-implementation aliases here are the whole point of the
 * arrangement: Application and Domain code depends on
 * BranchRepositoryInterface and CurrencyChangeGuardInterface, and only this
 * provider knows which concrete classes satisfy them. Swapping the currency
 * guard for a booking-aware implementation later is a one-line change here and
 * nowhere else.
 */
final class BranchProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            WeeklyScheduleSerializer::class,
            static fn (): WeeklyScheduleSerializer => new WeeklyScheduleSerializer()
        );

        $container->singleton(
            BranchMapper::class,
            static fn (Container $c): BranchMapper => new BranchMapper(
                $c->get(WeeklyScheduleSerializer::class)
            )
        );

        $container->singleton(
            WpdbBranchRepository::class,
            static fn (Container $c): WpdbBranchRepository => new WpdbBranchRepository(
                $c->get(wpdb::class),
                $c->get(LoggerInterface::class),
                $c->get(BranchMapper::class),
                $c->get(EventDispatcherInterface::class)
            )
        );

        $container->alias(BranchRepositoryInterface::class, WpdbBranchRepository::class);

        // Bookings now store money, so a branch that has taken any booking may no
        // longer change currency. This replaced NoFinancialRecordsGuard, whose
        // "no financial tables exist yet" premise expired when Booking shipped.
        // Exactly as the interface anticipated, only the binding changed — no
        // call site moved.
        $container->singleton(
            BookingBackedCurrencyChangeGuard::class,
            static fn (Container $c): BookingBackedCurrencyChangeGuard
                => new BookingBackedCurrencyChangeGuard(
                    $c->get(BookingRepositoryInterface::class)
                )
        );

        $container->alias(CurrencyChangeGuardInterface::class, BookingBackedCurrencyChangeGuard::class);

        // Branch shipped without an Application layer; the admin screens are its
        // first caller. Same shape as every other module: the service takes
        // Domain contracts plus the Core transaction boundary, never a concrete.
        $container->singleton(
            BranchService::class,
            static fn (Container $c): BranchService => new BranchService(
                $c->get(BranchRepositoryInterface::class),
                $c->get(CurrencyChangeGuardInterface::class),
                $c->get(TransactionInterface::class)
            )
        );
    }
}
