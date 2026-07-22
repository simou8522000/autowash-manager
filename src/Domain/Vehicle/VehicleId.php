<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle;

use AutoWashManager\Domain\Shared\AbstractId;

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
