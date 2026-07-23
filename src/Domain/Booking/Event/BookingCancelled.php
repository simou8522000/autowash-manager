<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A booking has been cancelled.
 *
 * Cancellation is legal from BOTH Scheduled and InProgress: a real car wash
 * sometimes abandons work already started. The previous status is carried so a
 * listener — and a future audit built from events (ADR-012 territory) — can tell
 * "cancelled before start" from "abandoned mid-wash" without a second event
 * class. The value is the BookingStatus backing string, never PII.
 *
 * Cancelled is terminal.
 */
final class BookingCancelled extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $bookingId,
        public readonly int $branchId,
        public readonly string $previousStatus,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'booking_cancelled';
    }

    public function payload(): array
    {
        return [
            'booking_id'      => $this->bookingId,
            'branch_id'       => $this->branchId,
            'previous_status' => $this->previousStatus,
        ];
    }
}
