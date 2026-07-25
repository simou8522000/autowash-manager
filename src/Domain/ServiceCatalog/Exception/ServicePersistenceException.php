<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\ServiceCatalog\Exception;

use RuntimeException;

/**
 * Raised when a service cannot be written for an operational reason.
 *
 * Business rule failures have their own homes — ServiceValidationException in the
 * Application layer for cross-aggregate rules, InvalidValueException in the
 * Domain for field rules. This one is reserved for a genuine persistence
 * failure, which is a support problem rather than a user error.
 *
 * Mirrors VehiclePersistenceException and BookingPersistenceException exactly.
 */
final class ServicePersistenceException extends RuntimeException
{
    public static function writeFailed(string $operation, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Service %s failed.%s',
                $operation,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }
}
