<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking;

use AutoWashManager\Domain\Shared\AbstractId;

/**
 * Identifier for a booking.
 *
 * Surrogate identity: bookings are referenced by many things over their life
 * (a customer, a vehicle, a future payment), so a stable numeric key rather than
 * the human-facing BookingReference is what those relations point at. The
 * reference is a business lookup key, not identity.
 */
final readonly class BookingId extends AbstractId
{
    protected static function label(): string
    {
        return 'Booking ID';
    }
}
