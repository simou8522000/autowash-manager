<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Inventory\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * An item has been discontinued: no longer reordered or shown on the stock
 * screen. Its record and history survive (ADR-018).
 */
final class InventoryItemDeactivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $inventoryItemId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'inventory_item_deactivated';
    }

    public function payload(): array
    {
        return [
            'inventory_item_id' => $this->inventoryItemId,
            'branch_id'         => $this->branchId,
        ];
    }
}
