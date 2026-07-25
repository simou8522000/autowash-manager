<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Vehicle\Command;

use AutoWashManager\Domain\Vehicle\VehicleId;

/**
 * The intent to take a vehicle off the branch's active roster.
 *
 * This is the only removal there is (ADR-018): a vehicle accrues bookings, and
 * deleting the record would orphan them. A sold car or a retired fleet vehicle
 * is deactivated, and its history survives.
 *
 * IT ALSO RELEASES THE PLATE. Only ACTIVE vehicles are checked for a duplicate,
 * so deactivating is what allows the same plate to be registered on a different
 * car — the ordinary case when a plate is transferred between vehicles. That is
 * a consequence worth knowing about, not a side effect to be worked around.
 */
final readonly class DeactivateVehicle
{
    public function __construct(
        public VehicleId $vehicleId,
    ) {
    }
}
