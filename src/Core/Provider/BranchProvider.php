<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\CurrencyChangeGuardInterface;
use AutoWashManager\Domain\Branch\NoFinancialRecordsGuard;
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

        // Phase 2 guard: no financial records can exist yet, so every currency
        // change is permitted. Replaced by a booking-aware implementation when
        // the payment domain lands — the alias is the only line that changes.
        $container->singleton(
            NoFinancialRecordsGuard::class,
            static fn (): NoFinancialRecordsGuard => new NoFinancialRecordsGuard()
        );

        $container->alias(CurrencyChangeGuardInterface::class, NoFinancialRecordsGuard::class);
    }
}
