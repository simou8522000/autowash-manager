<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Booking\Command;

use AutoWashManager\Domain\Booking\BookingId;

/**
 * The intent to record that a scheduled booking never turned up.
 *
 * Only legal from Scheduled: a booking already InProgress has, by definition,
 * shown up. Kept distinct from cancellation because the downstream meaning
 * differs — a no-show is unannounced and may feed reliability metrics or a
 * deposit policy.
 */
final readonly class MarkBookingNoShow
{
    public function __construct(
        public BookingId $bookingId,
    ) {
    }
}
