<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Inventory;

use AutoWashManager\Domain\Shared\AbstractId;

/**
 * Identifier for an inventory item (a consumable a branch stocks).
 *
 * Surrogate identity. The item's name is an editable business marker and can be
 * recycled once an old item is discontinued, so it could never be the key. The
 * numeric key is what a future consumption ledger will reference, and it survives
 * every rename.
 */
final readonly class InventoryItemId extends AbstractId
{
    protected static function label(): string
    {
        return 'Inventory Item ID';
    }
}
