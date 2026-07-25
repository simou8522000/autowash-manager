<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle\Exception;

use RuntimeException;

/**
 * Raised when a vehicle cannot be written for an operational reason.
 *
 * The business rule failures have their own homes, split by which layer can
 * actually enforce them: a cross-branch transfer is refused by the aggregate and
 * throws OwnershipTransferException from the Domain, while a duplicate active
 * plate spans other records and throws VehicleValidationException from the
 * Application layer. This one is reserved for a genuine persistence failure,
 * which is a support problem rather than a user error.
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
