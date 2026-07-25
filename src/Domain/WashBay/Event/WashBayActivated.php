<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\WashBay\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A wash bay has been returned to the branch's usable capacity.
 *
 * Recorded only on a real transition. Activating an already-active bay is a no-op
 * and records nothing, so a listener can trust that this event means the branch
 * genuinely gained capacity at this moment.
 */
final class WashBayActivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $washBayId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'wash_bay_activated';
    }

    public function payload(): array
    {
        return [
            'wash_bay_id' => $this->washBayId,
            'branch_id'   => $this->branchId,
        ];
    }
}
