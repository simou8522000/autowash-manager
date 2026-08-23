<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Inventory\Command;

use AutoWashManager\Domain\Inventory\InventoryItemId;

/**
 * The intent to change an item's stock by a signed amount: positive for stock
 * received, negative for stock consumed.
 */
final readonly class AdjustInventoryStock
{
    public function __construct(
        public InventoryItemId $itemId,
        public int $delta,
    ) {
    }
}
