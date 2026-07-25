<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Vehicle\Exception;

use AutoWashManager\Domain\Vehicle\PlateNumber;
use RuntimeException;

/**
 * Raised when a vehicle request violates a rule that spans more than one record.
 *
 * WHY THIS LIVES IN APPLICATION, NOT DOMAIN. The rule below needs something the
 * Vehicle aggregate cannot see: the other vehicles at its branch. The aggregate
 * never reaches across to another root, so the rule — and the exception
 * reporting it — belong to the orchestrator that does have that information.
 *
 * Rules the aggregate CAN enforce alone stay in the Domain and keep their own
 * exceptions: field rules throw InvalidValueException, and a cross-branch
 * ownership transfer throws OwnershipTransferException, because the aggregate is
 * handed the new owner's branch and refuses the move itself. A vehicle that
 * simply does not exist is reported by VehicleNotFoundException from the Domain,
 * not here.
 *
 * Mirrors ServiceValidationException, StaffValidationException and
 * WashBayValidationException — one validation exception per module, with a named
 * factory per rule.
 */
final class VehicleValidationException extends RuntimeException
{
    /**
     * Two ACTIVE vehicles at one branch cannot share a normalised plate.
     *
     * Enforced here rather than by a database UNIQUE constraint (approved
     * decision). A hard constraint would collide with legitimate plate re-use
     * over time — a sold car keeps its old, now-inactive record — whereas the
     * "active only" rule permits that while still catching the real error of two
     * live vehicles sharing a plate.
     *
     * Because the check is an application check rather than a constraint, a
     * narrow race exists between the check and the write; it is accepted and
     * documented as technical debt in docs/modules/vehicle.md.
     */
    public static function duplicateActivePlate(PlateNumber $plate): self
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
