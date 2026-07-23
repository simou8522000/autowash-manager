<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Booking\Command;

use AutoWashManager\Domain\Booking\BookingId;

/**
 * The intent to cancel a booking.
 *
 * Legal from Scheduled AND from InProgress — a real car wash sometimes abandons
 * work that has already begun. The aggregate records which of the two it was, so
 * the caller does not have to say.
 */
final readonly class CancelBooking
{
    public function __construct(
        public BookingId $bookingId,
    ) {
    }
}
