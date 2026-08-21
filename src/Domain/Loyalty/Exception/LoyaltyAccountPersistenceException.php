<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Loyalty\Exception;

use RuntimeException;

/**
 * Raised when a loyalty account cannot be written for an operational reason.
 *
 * Reserved for a genuine persistence failure — a support problem, not a user
 * error. Field rule failures (a non-positive or insufficient points amount) are
 * InvalidValueException in the Domain; the one-account-per-customer rule is
 * enforced in the Application layer. Mirrors WashBayPersistenceException.
 */
final class LoyaltyAccountPersistenceException extends RuntimeException
{
    public static function writeFailed(string $operation, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Loyalty account %s failed.%s',
                $operation,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }
}
