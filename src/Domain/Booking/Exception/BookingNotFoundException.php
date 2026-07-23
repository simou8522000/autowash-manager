<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking\Exception;

use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingReference;
use RuntimeException;

/**
 * Raised when a booking that must exist does not.
 *
 * Thrown by get(), never by find() — the pair states the caller's intent, exactly
 * as with VehicleNotFoundException and CustomerNotFoundException.
 */
final class BookingNotFoundException extends RuntimeException
{
    public static function withId(BookingId $id): self
    {
        return new self(sprintf('No booking exists with ID %d.', $id->toInt()));
    }

    public static function withReference(BookingReference $reference): self
    {
        return new self(sprintf('No booking exists with reference "%s".', $reference->value));
    }
}
