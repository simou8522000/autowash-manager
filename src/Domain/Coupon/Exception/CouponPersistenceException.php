<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Coupon\Exception;

use RuntimeException;

/**
 * Raised when a coupon cannot be written for an operational reason.
 *
 * Reserved for a genuine persistence failure — a support problem, not a user
 * error. Field rule failures are InvalidValueException in the Domain; the
 * duplicate-code rule is enforced in the Application layer. Mirrors
 * WashBayPersistenceException.
 */
final class CouponPersistenceException extends RuntimeException
{
    public static function writeFailed(string $operation, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Coupon %s failed.%s',
                $operation,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }
}
