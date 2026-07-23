<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Booking\Command;

use AutoWashManager\Domain\Booking\BookingId;
use DateTimeImmutable;

/**
 * The intent to move a booking to a new start time.
 *
 * Only the start is given: the duration comes from the booking's own lines, so
 * the new window is derived rather than supplied. A caller cannot stretch or
 * shrink a booking by rescheduling it.
 */
final readonly class RescheduleBooking
{
    public function __construct(
        public BookingId $bookingId,
        public DateTimeImmutable $newStart,
    ) {
    }
}
