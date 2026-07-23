<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A booking's scheduled window has been moved to a new start.
 *
 * Both the previous and the new start are carried as ISO-8601 UTC instants so a
 * listener (a notification, a calendar sync) can act on the change without a
 * second query. Instants are not personal data. Only the start is reported: the
 * duration is unchanged by a reschedule, so the new end is derivable.
 *
 * A reschedule is only legal while the booking is still Scheduled; the aggregate
 * enforces that before this event is ever recorded.
 */
final class BookingRescheduled extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $bookingId,
        public readonly int $branchId,
        public readonly string $previousStartUtc,
        public readonly string $newStartUtc,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'booking_rescheduled';
    }

    public function payload(): array
    {
        return [
            'booking_id'         => $this->bookingId,
            'branch_id'          => $this->branchId,
            'previous_start_utc' => $this->previousStartUtc,
            'new_start_utc'      => $this->newStartUtc,
        ];
    }
}
