<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Inventory\Command;

use AutoWashManager\Domain\Branch\BranchId;

/**
 * The intent to add a consumable to a branch's inventory.
 *
 * The branch is supplied rather than derived — the same shape as CreateWashBay.
 * Name and unit stay plain strings because normalisation is the aggregate's
 * business, and the uniqueness rule must be checked against the normalised name.
 */
final readonly class CreateInventoryItem
{
    public function __construct(
        public BranchId $branchId,
        public string $name,
        public string $unit,
        public int $stock = 0,
        public int $minimum = 0,
        public int $displayOrder = 0,
    ) {
    }
}
