<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\WashBay\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A wash bay has been taken out of the branch's usable capacity.
 *
 * This is how a decommissioned bay is recorded — there is no delete (ADR-018).
 * Historical records that reference this bay are untouched.
 *
 * The event says nothing about WHY, and nothing about FOR HOW LONG. A bay shut
 * for a fortnight's resurfacing is an availability window, which belongs to the
 * Scheduling module; this event means the bay has left the branch's capacity for
 * the foreseeable future. Recorded only on a real transition.
 *
 * A listener must not read it as "cancel that bay's bookings": nothing is
 * assigned to a bay yet, and when assignment exists, deciding what happens to
 * work already placed here is that module's call, not this event's.
 */
final class WashBayDeactivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $washBayId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'wash_bay_deactivated';
    }

    public function payload(): array
    {
        return [
            'wash_bay_id' => $this->washBayId,
            'branch_id'   => $this->branchId,
        ];
    }
}
