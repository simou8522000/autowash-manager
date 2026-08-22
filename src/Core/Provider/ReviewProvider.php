<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\Review\ReviewService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Domain\Review\ReviewRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\Review\ReviewMapper;
use AutoWashManager\Infrastructure\Persistence\Review\WpdbReviewRepository;
use wpdb;

/**
 * Wires the Review module: persistence and the application service.
 *
 * Mirrors CouponProvider. The repository takes no transaction (a review is one
 * row); the application service takes the transaction contract (ADR-010), the
 * branch repository to check a branch is active, and the customer repository to
 * check the reviewer belongs to that branch.
 *
 * No WordPress event bridge is registered: the EventDispatcher mirrors every
 * domain event to `awm_{event_name}`, so ReviewSubmitted surfaces as
 * `awm_review_submitted` for a listener (e.g. a WhatsApp thank-you) to hook.
 */
final class ReviewProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            ReviewMapper::class,
            static fn (): ReviewMapper => new ReviewMapper()
        );

        $container->singleton(
            WpdbReviewRepository::class,
            static fn (Container $c): WpdbReviewRepository => new WpdbReviewRepository(
                $c->get(wpdb::class),
                $c->get(LoggerInterface::class),
                $c->get(ReviewMapper::class),
                $c->get(EventDispatcherInterface::class)
            )
        );

        $container->alias(ReviewRepositoryInterface::class, WpdbReviewRepository::class);

        $container->singleton(
            ReviewService::class,
            static fn (Container $c): ReviewService => new ReviewService(
                $c->get(ReviewRepositoryInterface::class),
                $c->get(BranchRepositoryInterface::class),
                $c->get(CustomerRepositoryInterface::class),
                $c->get(TransactionInterface::class)
            )
        );
    }
}
