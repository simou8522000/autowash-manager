<?php

declare(strict_types=1);

namespace AutoWash\Manager\Domain\Vehicle;

use AutoWash\Manager\Domain\Shared\AbstractId;

/**
 * Identifier for a vehicle.
 */
final readonly class VehicleId extends AbstractId
{
    protected static function label(): string
    {
        return 'Vehicle ID';
    }
}
