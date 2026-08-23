<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Inventory\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A stocked item's fields changed — a rename, a unit change, a new minimum, or a
 * stock adjustment.
 *
 * Carries the changed field names so a listener (a low-stock alert, an audit
 * line) can react to what actually moved without diffing. Consecutive changes in
 * one operation are coalesced into a single event by the aggregate.
 */
final class InventoryItemUpdated extends AbstractDomainEvent
{
    /**
     * @param list<string> $changedFields
     */
    public function __construct(
        public readonly int $inventoryItemId,
        public readonly int $branchId,
        public readonly array $changedFields = [],
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'inventory_item_updated';
    }

    public function payload(): array
    {
        return [
            'inventory_item_id' => $this->inventoryItemId,
            'branch_id'         => $this->branchId,
            'changed_fields'    => $this->changedFields,
        ];
    }
}
