<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Review\Exception;

use RuntimeException;

/**
 * Raised when a review cannot be written for an operational reason.
 *
 * Reserved for a genuine persistence failure — a support problem, not a user
 * error. Field rule failures are InvalidValueException in the Domain. Mirrors
 * CouponPersistenceException.
 */
final class ReviewPersistenceException extends RuntimeException
{
    public static function writeFailed(string $operation, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Review %s failed.%s',
                $operation,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }
}
