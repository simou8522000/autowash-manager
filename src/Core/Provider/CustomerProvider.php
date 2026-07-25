<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\Customer\CustomerMapper;
use AutoWashManager\Infrastructure\Persistence\Customer\WpdbCustomerRepository;
use wpdb;

/**
 * Wires the Customer module: persistence and the application service.
 *
 * Mirrors BranchProvider exactly. Application and Domain depend on
 * CustomerRepositoryInterface; only this provider knows the concrete class.
 *
 * As with Staff and WashBay, the repository receives no TransactionInterface — a
 * customer is one row and its write is already atomic. The application service
 * does take it: it bounds the write so recorded events are released only after
 * the commit (ADR-010).
 */
final class CustomerProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            CustomerMapper::class,
            static fn (): CustomerMapper => new CustomerMapper()
        );

        $container->singleton(
            WpdbCustomerRepository::class,
            static fn (Container $c): WpdbCustomerRepository => new WpdbCustomerRepository(
                $c->get(wpdb::class),
                $c->get(LoggerInterface::class),
                $c->get(CustomerMapper::class),
                $c->get(EventDispatcherInterface::class)
            )
        );

        $container->alias(CustomerRepositoryInterface::class, WpdbCustomerRepository::class);

        $container->singleton(
            CustomerService::class,
            static fn (Container $c): CustomerService => new CustomerService(
                $c->get(CustomerRepositoryInterface::class),
                $c->get(BranchRepositoryInterface::class),
                $c->get(TransactionInterface::class)
            )
        );
    }
}
