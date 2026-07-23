<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A branch has stopped trading.
 *
 * This is the closest thing the system has to deleting a branch, and it is the
 * event downstream features must react to: future bookings at this location
 * need attention, staff need reassigning, and the branch must disappear from
 * public booking forms.
 *
 * Deliberately does NOT cancel future bookings itself. That is a business
 * decision with customer-facing consequences — refunds, notifications,
 * rescheduling offers — and belongs to a listener that can be given its own
 * policy, not to a state transition on an entity.
 */
final class BranchDeactivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $branchId,
        public readonly string $slug,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'branch_deactivated';
    }

    public function payload(): array
    {
        return [
            'branch_id' => $this->branchId,
            'slug'      => $this->slug,
        ];
    }
}
