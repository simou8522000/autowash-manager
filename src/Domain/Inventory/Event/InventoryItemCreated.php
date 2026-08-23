<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Inventory\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A consumable has been added to a branch's inventory.
 *
 * Identifiers only, matching every other creation event: the payload is mirrored
 * to a public WordPress action and the audit trail, and a listener needing the
 * name or quantities loads the record by id. Recorded at create() with a zero id;
 * the repository rewrites it in assignId() once the row exists.
 */
final class InventoryItemCreated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $inventoryItemId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'inventory_item_created';
    }

    public function payload(): array
    {
        return [
            'inventory_item_id' => $this->inventoryItemId,
            'branch_id'         => $this->branchId,
        ];
    }
}
