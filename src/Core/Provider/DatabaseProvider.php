<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Provider;

use AutoWash\Manager\Core\Container\Container;
use AutoWash\Manager\Core\Event\DeferringEventDispatcher;
use AutoWash\Manager\Core\Lifecycle\SchemaUpdaterInterface;
use AutoWash\Manager\Core\Lifecycle\Upgrader;
use AutoWash\Manager\Core\Logging\LoggerInterface;
use AutoWash\Manager\Database\Migration\MigrationRegistry;
use AutoWash\Manager\Database\Migration\Migrator;
use AutoWash\Manager\Database\Migration\Version\CreateInfrastructureTables;
use AutoWash\Manager\Database\Transaction\TransactionManager;
use wpdb;

/**
 * Wires the migration engine and the transaction manager.
 *
 * The migration registry is the one place a new migration must be added. Adding
 * a migration class without listing it here means it never runs — so the list is
 * kept adjacent to the import block where an omission is visible in review.
 */
final class DatabaseProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            MigrationRegistry::class,
            static function (Container $c): MigrationRegistry {
                /** @var wpdb $wpdb */
                $wpdb = $c->get(wpdb::class);

                // Every migration the plugin ships, in any order — the registry
                // sorts by version.
                return new MigrationRegistry([
                    new CreateInfrastructureTables($wpdb),
                ]);
            }
        );

        $container->singleton(
            Migrator::class,
            static fn (Container $c): Migrator => new Migrator(
                $c->get(MigrationRegistry::class),
                $c->get(LoggerInterface::class)
            )
        );

        // Core lifecycle components depend on this contract, never on Migrator
        // itself — Core may not import outer layers (ADR-014).
        $container->alias(SchemaUpdaterInterface::class, Migrator::class);

        $container->singleton(
            TransactionManager::class,
            static fn (Container $c): TransactionManager => new TransactionManager(
                $c->get(wpdb::class),
                $c->get(DeferringEventDispatcher::class),
                $c->get(LoggerInterface::class)
            )
        );

        $container->singleton(
            Upgrader::class,
            static fn (Container $c): Upgrader => new Upgrader(
                $c->get(SchemaUpdaterInterface::class),
                $c->get(LoggerInterface::class)
            )
        );
    }

    public function boot(Container $container): void
    {
        // Runtime upgrade detection, for installs updated without an activation
        // event. See Upgrader for why this is necessary.
        $this->registerSubscribers($container, [Upgrader::class]);
    }
}
