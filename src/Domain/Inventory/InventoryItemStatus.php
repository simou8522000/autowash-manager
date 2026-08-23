<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Inventory;

/**
 * Whether an inventory item is currently stocked and tracked at a branch.
 *
 * A SIMPLE TOGGLE, NOT A STATE MACHINE. Like WashBayStatus and ServiceStatus,
 * and unlike BookingStatus, there is no ordered progression and no illegal
 * transition: an item moves between Active and Inactive freely in either
 * direction, so this enum carries no transition table.
 *
 * Inactive means a discontinued consumable: no longer reordered or shown on the
 * stock screen, but its record — and any consumption history that will come to
 * point at it — survives. There is no Deleted case (ADR-018).
 *
 * "Low stock" is deliberately NOT a status here. It is a derived fact — stock at
 * or below the minimum — that changes every time stock moves, so storing it as a
 * status would create a second source of truth that goes wrong the first time a
 * quantity is adjusted. It is computed from the quantities, never stored.
 */
enum InventoryItemStatus: string
{
    case Active   = 'active';
    case Inactive = 'inactive';

    public function isActive(): bool
    {
        return self::Active === $this;
    }
}
