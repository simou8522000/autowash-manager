<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Booking\Command;

use AutoWashManager\Domain\Booking\BookingId;

/**
 * The intent to begin work on a booking: Scheduled → InProgress.
 *
 * A command object for a single identifier looks like ceremony, but it keeps the
 * service's surface uniform and gives every use case one typed thing to build.
 * When starting a wash later needs more — the bay used, the employee assigned —
 * the field is added here without changing the service signature.
 */
final readonly class StartBooking
{
    public function __construct(
        public BookingId $bookingId,
    ) {
    }
}
