<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle\Exception;

use AutoWashManager\Domain\Vehicle\PlateNumber;
use RuntimeException;

/**
 * Raised when registering or re-plating would produce two ACTIVE vehicles with
 * the same normalised plate at one branch.
 *
 * This rule is enforced in the Application layer, not by a database UNIQUE
 * constraint (approved decision). A hard constraint would collide with
 * legitimate plate re-use over time — a sold car keeps its old, now-inactive
 * record — whereas the "active only" rule permits that while still catching the
 * real error of two live vehicles sharing a plate.
 *
 * Because the check is an application check rather than a constraint, a narrow
 * race exists between the check and the write; it is accepted and documented as
 * technical debt in docs/modules/vehicle.md.
 */
final class DuplicateActivePlateException extends RuntimeException
{
    public static function forPlate(PlateNumber $plate): self
    {
        return new self(
            sprintf(
                'An active vehicle with the plate "%s" already exists at this branch. '
                . 'Deactivate the existing vehicle first, or correct the plate.',
                $plate->display()
            )
        );
    }
}
