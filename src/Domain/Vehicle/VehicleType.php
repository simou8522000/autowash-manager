<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle;

/**
 * The body/size class of a vehicle.
 *
 * This is the wash-relevant dimension: a wash prices and schedules on size and
 * body shape (a truck takes longer and costs more than a motorcycle), not on
 * engine or drivetrain. Stored as an enum so it is a fixed, queryable set that
 * future size-based pricing can rely on.
 *
 * `Other` is the deliberate escape valve for anything the fixed set does not
 * cover, so an unusual vehicle can still be registered without expanding the
 * enum on the spot.
 */
enum VehicleType: string
{
    case Car        = 'car';
    case Suv        = 'suv';
    case Truck      = 'truck';
    case Van        = 'van';
    case Motorcycle = 'motorcycle';
    case Other      = 'other';

    /**
     * Resolves a stored value, falling back to Other for anything unrecognised.
     *
     * A stored value can be edited by hand or arrive from an import; an unknown
     * type must not make the vehicle unloadable.
     */
    public static function fromStringOrOther(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::Other;
    }
}
