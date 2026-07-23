<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A scheduled booking did not turn up: it moved from Scheduled to NoShow.
 *
 * Distinct from a cancellation because the downstream meaning differs — a no-show
 * is unannounced and may feed reliability metrics or a deposit policy, whereas a
 * cancellation was a deliberate act. NoShow is terminal and only reachable from
 * Scheduled (a booking already InProgress has, by definition, shown up).
 */
final class BookingNoShow extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $bookingId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'booking_no_show';
    }

    public function payload(): array
    {
        return [
            'booking_id' => $this->bookingId,
            'branch_id'  => $this->branchId,
        ];
    }
}
