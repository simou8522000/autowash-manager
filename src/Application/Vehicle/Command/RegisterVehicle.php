<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Vehicle\Command;

use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\VehicleType;

/**
 * The intent to register a vehicle for a customer.
 *
 * A command object rather than a long argument list: registration has one
 * required relationship (the owner), one required lookup key (the plate), one
 * required classification (the type), and a handful of optional descriptors.
 * Bundling them keeps the service method readable and gives the presentation
 * layer a single, typed thing to build.
 *
 * It carries Domain value objects, not raw strings — the boundary that turns
 * untrusted input into validated values sits above this, so by the time a
 * command exists every value in it is already valid.
 */
final readonly class RegisterVehicle
{
    public function __construct(
        public CustomerId $customerId,
        public PlateNumber $plate,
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
