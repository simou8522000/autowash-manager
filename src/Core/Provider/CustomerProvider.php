<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\Customer\CustomerMapper;
use AutoWashManager\Infrastructure\Persistence\Customer\WpdbCustomerRepository;
use wpdb;

/**
 * Wires the Customer domain's persistence.
 *
 * Mirrors BranchProvider exactly. Application and Domain depend on
 * CustomerRepositoryInterface; only this provider knows the concrete class.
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
    }
}
