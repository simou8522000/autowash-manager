<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Payment\Exception;

use RuntimeException;

/**
 * Raised when a payment cannot be written for an operational reason.
 *
 * Reserved for a genuine persistence failure — a support problem, not a user
 * error. Field-level rule failures are InvalidValueException in the Domain.
 * Mirrors WashBayPersistenceException exactly.
 */
final class PaymentPersistenceException extends RuntimeException
{
    public static function writeFailed(string $operation, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Payment %s failed.%s',
                $operation,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }
}
