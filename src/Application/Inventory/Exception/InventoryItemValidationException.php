<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Inventory\Exception;

use AutoWashManager\Domain\Branch\BranchId;
use RuntimeException;

/**
 * Raised when an inventory request violates a rule that spans more than one
 * aggregate — the branch's state, or the other items at that branch — which the
 * InventoryItem aggregate cannot see. Rules the aggregate can enforce alone
 * (name/unit not empty, quantities not negative) stay in the Domain and throw
 * InvalidValueException. Mirrors WashBayValidationException.
 */
final class InventoryItemValidationException extends RuntimeException
{
    public static function branchInactive(BranchId $branchId): self
    {
        return new self(
            sprintf('Branch %d is not active and cannot have inventory added to it.', $branchId->toInt())
        );
    }

    public static function duplicateActiveName(BranchId $branchId, string $name): self
    {
        return new self(
            sprintf(
                'An active inventory item named "%s" already exists at branch %d. '
                . 'Discontinue it first, or choose another name.',
                $name,
                $branchId->toInt()
            )
        );
    }
}
