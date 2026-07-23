<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle\Exception;

use RuntimeException;

/**
 * Raised when a vehicle cannot be written for an operational reason.
 *
 * The business rule failures — a duplicate active plate, a cross-branch transfer
 * — have their own dedicated exceptions (DuplicateActivePlateException,
 * OwnershipTransferException). This one is reserved for a genuine persistence
 * failure, which is a support problem rather than a user error.
 */
final class VehiclePersistenceException extends RuntimeException
{
    public static function writeFailed(string $operation, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Vehicle %s failed.%s',
                $operation,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }
}
