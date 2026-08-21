<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Inventory\Exception;

use AutoWashManager\Domain\Inventory\InventoryItemId;
use RuntimeException;

/**
 * Raised when an inventory item that must exist does not.
 *
 * Thrown by get(), never by find() — the pair states the caller's intent.
 */
final class InventoryItemNotFoundException extends RuntimeException
{
    public static function withId(InventoryItemId $id): self
    {
        return new self(sprintf('No inventory item exists with ID %d.', $id->toInt()));
    }
}
