<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Vehicle\Command;

use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Vehicle\VehicleId;

/**
 * The intent to move a vehicle to a new owner.
 *
 * ITS OWN COMMAND, because ownership is a business event rather than a field.
 * The aggregate records VehicleOwnershipTransferred, which is deliberately never
 * coalesced into VehicleUpdated: "this car changed hands" is a different fact
 * from "this car's colour was corrected", and a listener that cares about one
 * rarely cares about the other.
 *
 * THE NEW OWNER'S BRANCH IS NOT CARRIED. The service loads the customer and
 * supplies their branch to the aggregate, which asserts it matches the vehicle's
 * own. Letting a caller state the branch would let a request assert the very
 * thing being verified.
 *
 * A cross-branch transfer is refused (v1 scope): a car follows its owner only
 * within one location, because its history belongs to that location.
 */
final readonly class TransferVehicleOwnership
{
    public function __construct(
        public VehicleId $vehicleId,
        public CustomerId $newOwnerId,
    ) {
    }
}
