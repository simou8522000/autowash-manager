<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\Inventory\InventoryService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Inventory\InventoryItemRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\Inventory\InventoryItemMapper;
use AutoWashManager\Infrastructure\Persistence\Inventory\WpdbInventoryItemRepository;
use wpdb;

/**
 * Wires the Inventory module: persistence and the application service.
 *
 * Mirrors WashBayProvider — the shape every single-table aggregate uses. The
 * repository takes no transaction (an item is one row); the application service
 * takes the transaction contract so recorded events are released only after the
 * commit (ADR-010), and takes the branch repository to check a branch is active
 * before stocking it.
 *
 * No WordPress event bridge is registered: the EventDispatcher mirrors every
 * domain event to `awm_{event_name}` generically, so the four Inventory events
 * surface as `awm_inventory_item_created` and siblings automatically.
 */
final class InventoryProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            InventoryItemMapper::class,
            static fn (): InventoryItemMapper => new InventoryItemMapper()
        );

        $container->singleton(
            WpdbInventoryItemRepository::class,
            static fn (Container $c): WpdbInventoryItemRepository => new WpdbInventoryItemRepository(
                $c->get(wpdb::class),
                $c->get(LoggerInterface::class),
                $c->get(InventoryItemMapper::class),
                $c->get(EventDispatcherInterface::class)
            )
        );

        $container->alias(InventoryItemRepositoryInterface::class, WpdbInventoryItemRepository::class);

        $container->singleton(
            InventoryService::class,
            static fn (Container $c): InventoryService => new InventoryService(
                $c->get(InventoryItemRepositoryInterface::class),
                $c->get(BranchRepositoryInterface::class),
                $c->get(TransactionInterface::class)
            )
        );
    }
}
