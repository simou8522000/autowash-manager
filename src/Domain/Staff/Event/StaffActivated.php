<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Staff\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A staff member has been returned to the branch's roster.
 *
 * Recorded only on a real transition. Activating an already-active member is a
 * no-op and records nothing, so a listener can trust that this event means the
 * person genuinely rejoined the roster at this moment.
 */
final class StaffActivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $staffId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'staff_activated';
    }

    public function payload(): array
    {
        return [
            'staff_id'  => $this->staffId,
            'branch_id' => $this->branchId,
        ];
    }
}
