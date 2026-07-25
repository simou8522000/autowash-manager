<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Vehicle\Command;

use AutoWashManager\Domain\Vehicle\VehicleId;

/**
 * The intent to return a vehicle to the branch's active roster.
 *
 * UNLIKE ActivateCustomer, THIS CAN BE REFUSED. A deactivated vehicle releases
 * its plate — that release is exactly what makes legitimate plate re-use
 * possible — so another car may have taken it meanwhile. The service re-checks
 * before letting the vehicle back in, the same way ActivateService and
 * ActivateWashBay re-check their names.
 */
final readonly class ActivateVehicle
{
    public function __construct(
        public VehicleId $vehicleId,
    ) {
    }
}
