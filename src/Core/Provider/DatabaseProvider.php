<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\DeferringEventDispatcher;
use AutoWashManager\Core\Config\Config;
use AutoWashManager\Core\Lifecycle\InstallationSeederInterface;
use AutoWashManager\Core\Lifecycle\SchemaUpdaterInterface;
use AutoWashManager\Core\Lifecycle\Upgrader;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Database\Migration\MigrationRegistry;
use AutoWashManager\Database\Migration\Migrator;
use AutoWashManager\Database\Migration\Version\AddComparableNameColumns;
use AutoWashManager\Database\Migration\Version\AddPaymentCouponColumn;
use AutoWashManager\Database\Migration\Version\AddStaffRoleAndCommission;
use AutoWashManager\Database\Migration\Version\CreateBookingTables;
use AutoWashManager\Database\Migration\Version\CreateBranchTable;
use AutoWashManager\Database\Migration\Version\CreateCustomerTable;
use AutoWashManager\Database\Migration\Version\CreateInfrastructureTables;
use AutoWashManager\Database\Migration\Version\CreateServiceTable;
use AutoWashManager\Database\Migration\Version\CreateStaffTable;
use AutoWashManager\Database\Migration\Version\CreateVehicleTable;
use AutoWashManager\Database\Migration\Version\CreateCouponTable;
use AutoWashManager\Database\Migration\Version\CreateInventoryTable;
use AutoWashManager\Database\Migration\Version\CreateLoyaltyTable;
use AutoWashManager\Database\Migration\Version\CreatePaymentTable;
use AutoWashManager\Database\Migration\Version\CreateReviewTable;
use AutoWashManager\Database\Migration\Version\CreateWashBayTable;
use AutoWashManager\Database\Seed\DefaultBranchSeeder;
use AutoWashManager\Database\Transaction\TransactionManager;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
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
                    new CreateBranchTable($wpdb),
                    new CreateCustomerTable($wpdb),
                    new CreateVehicleTable($wpdb),
                    new CreateBookingTables($wpdb),
                    new CreateServiceTable($wpdb),
                    new CreateStaffTable($wpdb),
                    new CreateWashBayTable($wpdb),
                    new AddComparableNameColumns($wpdb),
                    new CreatePaymentTable($wpdb),
                    new CreateInventoryTable($wpdb),
                    new CreateLoyaltyTable($wpdb),
                    new CreateCouponTable($wpdb),
                    new CreateReviewTable($wpdb),
                    new AddPaymentCouponColumn($wpdb),
                    new AddStaffRoleAndCommission($wpdb),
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

        // The Application layer controls transaction boundaries through this
        // Core contract, never the Database concrete (Application → Database is
        // forbidden). Same inversion as SchemaUpdaterInterface (ADR-014).
        $container->alias(TransactionInterface::class, TransactionManager::class);

        $container->singleton(
            Upgrader::class,
            static fn (Container $c): Upgrader => new Upgrader(
                $c->get(SchemaUpdaterInterface::class),
                $c->get(LoggerInterface::class)
            )
        );

        $container->singleton(
            DefaultBranchSeeder::class,
            static fn (Container $c): DefaultBranchSeeder => new DefaultBranchSeeder(
                $c->get(BranchRepositoryInterface::class),
                $c->get(Config::class),
                $c->get(LoggerInterface::class)
            )
        );

        // Core lifecycle (the Activator) depends on this contract, not the
        // concrete seeder — the ADR-014 inversion again.
        $container->alias(InstallationSeederInterface::class, DefaultBranchSeeder::class);
    }

    public function boot(Container $container): void
    {
        // Runtime upgrade detection, for installs updated without an activation
        // event. See Upgrader for why this is necessary.
        $this->registerSubscribers($container, [Upgrader::class]);
    }
}
