<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Customer\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A customer has been removed from the active roster.
 *
 * This is as close as the system comes to deleting a customer. It does NOT
 * cascade to their vehicles or bookings, and it is NOT erasure — the record and
 * its history remain. Downstream features that must react (excluding the
 * customer from booking flows, for instance) listen for this event.
 */
final class CustomerDeactivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $customerId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'customer_deactivated';
    }

    public function payload(): array
    {
        return [
            'customer_id' => $this->customerId,
            'branch_id'   => $this->branchId,
        ];
    }
}
