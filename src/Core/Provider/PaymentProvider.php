<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\Payment\PaymentService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Payment\PaymentRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\Payment\PaymentMapper;
use AutoWashManager\Infrastructure\Persistence\Payment\WpdbPaymentRepository;
use wpdb;

/**
 * Wires the Payments module: persistence and the application service.
 *
 * Mirrors WashBayProvider — the shape every single-table aggregate uses. The
 * repository receives no TransactionInterface, because a payment is one row and
 * its write is already atomic; the application service takes the transaction
 * contract so recorded events are released only after the commit (ADR-010).
 *
 * No WordPress event bridge is registered: the EventDispatcher mirrors every
 * domain event to `awm_{event_name}` generically, so PaymentRecorded already
 * surfaces as `awm_payment_recorded` without a line of module-specific code.
 */
final class PaymentProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            PaymentMapper::class,
            static fn (): PaymentMapper => new PaymentMapper()
        );

        $container->singleton(
            WpdbPaymentRepository::class,
            static fn (Container $c): WpdbPaymentRepository => new WpdbPaymentRepository(
                $c->get(wpdb::class),
                $c->get(LoggerInterface::class),
                $c->get(PaymentMapper::class),
                $c->get(EventDispatcherInterface::class)
            )
        );

        $container->alias(PaymentRepositoryInterface::class, WpdbPaymentRepository::class);

        $container->singleton(
            PaymentService::class,
            static fn (Container $c): PaymentService => new PaymentService(
                $c->get(PaymentRepositoryInterface::class),
                $c->get(TransactionInterface::class)
            )
        );
    }
}
