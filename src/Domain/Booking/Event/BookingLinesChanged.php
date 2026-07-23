<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A booking's line-up has been replaced.
 *
 * The payload states the fact, not the contents. The new lines carry snapshot
 * prices and durations that recompute the booking's total and window, but that
 * detail is business data loaded by id when needed, not broadcast on a public
 * action. Changing the lines is only legal while the booking is Scheduled.
 */
final class BookingLinesChanged extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $bookingId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'booking_lines_changed';
    }

    public function payload(): array
    {
        return [
            'booking_id' => $this->bookingId,
            'branch_id'  => $this->branchId,
        ];
    }
}
