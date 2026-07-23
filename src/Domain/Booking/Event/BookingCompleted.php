<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A booking has been completed: it moved from InProgress to Completed.
 *
 * Completed is terminal. No money moves here — payment is a separate concern and
 * a separate module; this event states only that the work is done.
 */
final class BookingCompleted extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $bookingId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'booking_completed';
    }

    public function payload(): array
    {
        return [
            'booking_id' => $this->bookingId,
            'branch_id'  => $this->branchId,
        ];
    }
}
