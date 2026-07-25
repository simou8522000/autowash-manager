<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Vehicle\Command;

use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\VehicleId;

/**
 * The intent to re-plate a vehicle.
 *
 * ITS OWN COMMAND, because it is the one descriptive edit that can be refused:
 * no two ACTIVE vehicles at a branch may share a plate. Plates are renewed,
 * personalised and transferred between cars, so the operation is ordinary; it
 * simply cannot silently take a plate another active vehicle holds.
 *
 * The identity is untouched. VehicleId never changes, so a re-plated car keeps
 * every booking that points at it — which is precisely why the plate is a lookup
 * key and not the identity.
 */
final readonly class ChangeVehiclePlate
{
    public function __construct(
        public VehicleId $vehicleId,
        public PlateNumber $plate,
    ) {
    }
}
