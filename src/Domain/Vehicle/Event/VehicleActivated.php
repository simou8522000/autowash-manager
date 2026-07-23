<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A vehicle has been returned to the active roster.
 *
 * Emitted only on an actual transition, so a listener may treat every
 * occurrence as a real state change.
 */
final class VehicleActivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $vehicleId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'vehicle_activated';
    }

    public function payload(): array
    {
        return [
            'vehicle_id' => $this->vehicleId,
            'branch_id'  => $this->branchId,
        ];
    }
}
