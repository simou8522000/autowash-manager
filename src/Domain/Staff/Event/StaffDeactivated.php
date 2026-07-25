<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Staff\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A staff member has been taken off the branch's roster.
 *
 * This is how a leaver is recorded — there is no delete (ADR-018). Historical
 * records that reference this person are untouched.
 *
 * The event says nothing about WHY: resignation, dismissal and extended leave are
 * employment concerns that belong to a future module, not to a roster flag.
 * Recorded only on a real transition.
 */
final class StaffDeactivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $staffId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'staff_deactivated';
    }

    public function payload(): array
    {
        return [
            'staff_id'  => $this->staffId,
            'branch_id' => $this->branchId,
        ];
    }
}
