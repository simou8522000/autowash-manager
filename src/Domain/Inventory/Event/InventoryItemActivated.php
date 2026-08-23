<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Inventory\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A discontinued item has been returned to the branch's tracked inventory.
 */
final class InventoryItemActivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $inventoryItemId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'inventory_item_activated';
    }

    public function payload(): array
    {
        return [
            'inventory_item_id' => $this->inventoryItemId,
            'branch_id'         => $this->branchId,
        ];
    }
}
