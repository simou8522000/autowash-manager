<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking\Exception;

use AutoWashManager\Domain\Booking\BookingStatus;
use RuntimeException;

/**
 * Raised when a booking is asked to perform an action its current status forbids.
 *
 * Every illegal business action throws; none is silently ignored. Completing a
 * cancelled booking, starting one that is already in progress, or rescheduling a
 * booking after work has begun are all mistakes in the caller, and a mistake that
 * fails loudly is one that gets fixed. A silent no-op would let the caller believe
 * a state change happened when it did not.
 */
final class BookingTransitionException extends RuntimeException
{
    public static function illegal(BookingStatus $from, BookingStatus $to): self
    {
        $allowed = $from->allowedTransitions();

        $allowedText = $allowed === []
            ? 'none — it is a terminal state'
            : implode(', ', array_map(static fn (BookingStatus $s): string => $s->value, $allowed));

        return new self(
            sprintf(
                'Cannot transition a booking from "%s" to "%s". Allowed from "%s": %s.',
                $from->value,
                $to->value,
                $from->value,
                $allowedText
            )
        );
    }

    public static function requiresScheduled(BookingStatus $current, string $action): self
    {
        return new self(
            sprintf(
                'Cannot %s a booking while it is "%s"; that is only permitted while it is "scheduled".',
                $action,
                $current->value
            )
        );
    }
}
