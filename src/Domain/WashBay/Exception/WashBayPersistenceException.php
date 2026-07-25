<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\WashBay\Exception;

use RuntimeException;

/**
 * Raised when a wash bay cannot be written for an operational reason.
 *
 * Business rule failures have their own homes — WashBayValidationException in the
 * Application layer for cross-aggregate rules, InvalidValueException in the
 * Domain for field rules. This one is reserved for a genuine persistence
 * failure, which is a support problem rather than a user error.
 *
 * ADDED WITH THE REPOSITORY, NOT WITH THE AGGREGATE. The Domain slice
 * deliberately shipped without it: the project's standing policy is that a
 * PersistenceException appears only once a repository implementation actually
 * needs one, which is now. Nothing in the frozen aggregate, its events or its
 * repository contract changed to accommodate it.
 *
 * Mirrors ServicePersistenceException and StaffPersistenceException exactly.
 */
final class WashBayPersistenceException extends RuntimeException
{
    public static function writeFailed(string $operation, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Wash bay %s failed.%s',
                $operation,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }
}
