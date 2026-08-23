<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\Loyalty\LoyaltyService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Loyalty\LoyaltyAccountRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\Loyalty\LoyaltyAccountMapper;
use AutoWashManager\Infrastructure\Persistence\Loyalty\WpdbLoyaltyAccountRepository;
use wpdb;

/**
 * Wires the Loyalty module: persistence and the application service.
 *
 * Mirrors WashBayProvider. The repository takes no transaction (an account is one
 * row); the application service takes the transaction contract (ADR-010) and the
 * branch repository to check a branch is active before opening accounts on it.
 *
 * No WordPress event bridge is registered: the EventDispatcher mirrors every
 * domain event to `awm_{event_name}`, so the loyalty events surface as
 * `awm_loyalty_account_opened`, `awm_loyalty_points_earned` and siblings.
 */
final class LoyaltyProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            LoyaltyAccountMapper::class,
            static fn (): LoyaltyAccountMapper => new LoyaltyAccountMapper()
        );

        $container->singleton(
            WpdbLoyaltyAccountRepository::class,
            static fn (Container $c): WpdbLoyaltyAccountRepository => new WpdbLoyaltyAccountRepository(
                $c->get(wpdb::class),
                $c->get(LoggerInterface::class),
                $c->get(LoyaltyAccountMapper::class),
                $c->get(EventDispatcherInterface::class)
            )
        );

        $container->alias(LoyaltyAccountRepositoryInterface::class, WpdbLoyaltyAccountRepository::class);

        $container->singleton(
            LoyaltyService::class,
            static fn (Container $c): LoyaltyService => new LoyaltyService(
                $c->get(LoyaltyAccountRepositoryInterface::class),
                $c->get(BranchRepositoryInterface::class),
                $c->get(TransactionInterface::class)
            )
        );
    }
}
