<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Vehicle\Command;

use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleType;

/**
 * The intent to correct a vehicle's descriptive details.
 *
 * ONE COMMAND FOR WHAT THE AGGREGATE SPLITS INTO FOUR MUTATORS. Type, VIN,
 * specification and notes are separate concerns to the aggregate, which records
 * each field it actually changed — but to an operator they are one form, saved
 * once. Four commands for one screen would be four round trips through the
 * service to describe a single intent, so they are bundled here and unpacked
 * against the aggregate. Same shape as UpdateCustomerDetails and
 * UpdateStaffDetails.
 *
 * THE PLATE IS DELIBERATELY ABSENT. It is the vehicle's business lookup key and
 * changing it must re-check the active-plate rule, so it travels as its own
 * command rather than riding along with a colour correction. Merging the two
 * would make every note edit pay for a uniqueness query it does not need — the
 * same reasoning that keeps the phone out of UpdateCustomerDetails.
 *
 * THE OWNER IS ALSO ABSENT, for a stronger reason: ownership changes only
 * through a transfer, which emits its own domain event. A field edit must never
 * be able to move a car between customers.
 *
 * A null value means "not held", and clearing an existing one is a real change
 * the aggregate records.
 */
final readonly class UpdateVehicleDetails
{
    public function __construct(
        public VehicleId $vehicleId,
        public VehicleType $type,
        public ?string $vin = null,
        public ?string $make = null,
        public ?string $model = null,
        public ?int $modelYear = null,
        public ?string $color = null,
        public ?string $notes = null,
    ) {
    }
}
