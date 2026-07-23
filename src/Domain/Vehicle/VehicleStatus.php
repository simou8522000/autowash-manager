<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle;

/**
 * Whether a vehicle is on the branch's active roster.
 *
 * No Deleted case (ADR-018). A vehicle accrues bookings; removing it would
 * orphan or destroy that history. Inactive removes it from the active roster —
 * a sold car, a decommissioned fleet vehicle — while the record and its bookings
 * survive.
 *
 * Inactive is also what allows a plate to be re-used: only ACTIVE vehicles are
 * checked for a duplicate plate at a branch, so a deactivated old record never
 * blocks registering the same plate on a new car.
 */
enum VehicleStatus: string
{
    case Active   = 'active';
    case Inactive = 'inactive';

    public function isActive(): bool
    {
        return self::Active === $this;
    }
}
