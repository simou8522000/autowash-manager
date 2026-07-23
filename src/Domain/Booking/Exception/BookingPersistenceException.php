<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking\Exception;

use RuntimeException;

/**
 * Raised when a booking cannot be written for an operational reason.
 *
 * Business rule failures have their own dedicated exceptions
 * (BookingTransitionException in the Domain, BookingValidationException in the
 * Application layer). This one is reserved for a genuine persistence failure,
 * which is a support problem rather than a user error.
 *
 * A booking spans two tables, so the line-synchronisation failures are named
 * separately from the parent row: knowing which half of the write failed is the
 * difference between a five-minute and a five-hour support ticket.
 */
final class BookingPersistenceException extends RuntimeException
{
    public static function writeFailed(string $operation, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Booking %s failed.%s',
                $operation,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }

    public static function lineWriteFailed(string $operation, int $position, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Booking line %s failed at position %d.%s',
                $operation,
                $position,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }
}
