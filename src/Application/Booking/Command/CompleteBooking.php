<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Booking\Command;

use AutoWashManager\Domain\Booking\BookingId;

/**
 * The intent to complete a booking: InProgress → Completed.
 *
 * Completing records that the work is done. No money moves here — payment is a
 * separate module and a separate decision (ADR-012 territory).
 */
final readonly class CompleteBooking
{
    public function __construct(
        public BookingId $bookingId,
    ) {
    }
}
