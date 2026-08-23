<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Inventory\Exception;

use RuntimeException;

/**
 * Raised when an inventory item cannot be written for an operational reason.
 *
 * Reserved for a genuine persistence failure — a support problem, not a user
 * error. Field rule failures are InvalidValueException in the Domain; the
 * duplicate-name rule is enforced in the Application layer. Mirrors
 * WashBayPersistenceException exactly.
 */
final class InventoryItemPersistenceException extends RuntimeException
{
    public static function writeFailed(string $operation, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Inventory item %s failed.%s',
                $operation,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }
}
