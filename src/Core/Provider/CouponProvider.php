<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\Coupon\CouponService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Coupon\CouponRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\Coupon\CouponMapper;
use AutoWashManager\Infrastructure\Persistence\Coupon\WpdbCouponRepository;
use wpdb;

/**
 * Wires the Coupon module: persistence and the application service.
 *
 * Mirrors WashBayProvider. The repository takes no transaction (a coupon is one
 * row); the application service takes the transaction contract (ADR-010) and the
 * branch repository to check a branch is active before issuing coupons.
 *
 * No WordPress event bridge is registered: the EventDispatcher mirrors every
 * domain event to `awm_{event_name}`, so the four coupon events surface as
 * `awm_coupon_created`, `awm_coupon_redeemed` and siblings.
 */
final class CouponProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            CouponMapper::class,
            static fn (): CouponMapper => new CouponMapper()
        );

        $container->singleton(
            WpdbCouponRepository::class,
            static fn (Container $c): WpdbCouponRepository => new WpdbCouponRepository(
                $c->get(wpdb::class),
                $c->get(LoggerInterface::class),
                $c->get(CouponMapper::class),
                $c->get(EventDispatcherInterface::class)
            )
        );

        $container->alias(CouponRepositoryInterface::class, WpdbCouponRepository::class);

        $container->singleton(
            CouponService::class,
            static fn (Container $c): CouponService => new CouponService(
                $c->get(CouponRepositoryInterface::class),
                $c->get(BranchRepositoryInterface::class),
                $c->get(TransactionInterface::class)
            )
        );
    }
}
