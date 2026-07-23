<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Booking\Command;

use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingLine;

/**
 * The intent to replace a booking's line-up wholesale.
 *
 * Replacement rather than add/remove/edit: lines have no identity of their own
 * (deliberately), so there is nothing stable to address an individual edit to.
 * Sending the complete intended list is also idempotent — the aggregate compares
 * it with what it holds and does nothing when they match.
 */
final readonly class ReplaceBookingLines
{
    /**
     * @param list<BookingLine> $lines
     */
    public function __construct(
        public BookingId $bookingId,
        public array $lines,
    ) {
    }
}
