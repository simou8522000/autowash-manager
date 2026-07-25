<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Staff\Exception;

use RuntimeException;

/**
 * Raised when a staff record cannot be written for an operational reason.
 *
 * Business rule failures have their own homes — StaffValidationException in the
 * Application layer for cross-aggregate rules, InvalidValueException in the
 * Domain for field rules. This one is reserved for a genuine persistence
 * failure, which is a support problem rather than a user error.
 *
 * Mirrors VehiclePersistenceException and ServicePersistenceException exactly.
 */
final class StaffPersistenceException extends RuntimeException
{
    public static function writeFailed(string $operation, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Staff %s failed.%s',
                $operation,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }
}
