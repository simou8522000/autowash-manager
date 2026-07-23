<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A vehicle has been removed from the active roster.
 *
 * Not a deletion: the record and its booking history remain. Deactivating also
 * frees the plate — only active vehicles are checked for a duplicate plate — so
 * a sold car's old record never blocks re-registering the plate on a new one.
 */
final class VehicleDeactivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $vehicleId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'vehicle_deactivated';
    }

    public function payload(): array
    {
        return [
            'vehicle_id' => $this->vehicleId,
            'branch_id'  => $this->branchId,
        ];
    }
}
