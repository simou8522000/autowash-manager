<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * Work on a booking has begun: it moved from Scheduled to InProgress.
 */
final class BookingStarted extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $bookingId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'booking_started';
    }

    public function payload(): array
    {
        return [
            'booking_id' => $this->bookingId,
            'branch_id'  => $this->branchId,
        ];
    }
}
