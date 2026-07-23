<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A new booking has been scheduled.
 *
 * The payload carries identifiers only. The customer, the vehicle, the line-up
 * and the money total are deliberately excluded: this payload is mirrored to a
 * public WordPress action and the audit trail (§14.8), and a booking's contents
 * are business data a third-party listener has no automatic right to. A listener
 * that needs them loads the booking by id.
 *
 * Recorded at schedule() time with a zero id; the repository rewrites it with the
 * real id in assignId() once the row exists (same pattern as VehicleCreated).
 */
final class BookingCreated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $bookingId,
        public readonly int $branchId,
        public readonly int $customerId,
        public readonly int $vehicleId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'booking_created';
    }

    public function payload(): array
    {
        return [
            'booking_id'  => $this->bookingId,
            'branch_id'   => $this->branchId,
            'customer_id' => $this->customerId,
            'vehicle_id'  => $this->vehicleId,
        ];
    }
}
