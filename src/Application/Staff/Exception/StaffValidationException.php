<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Staff\Exception;

use AutoWashManager\Domain\Branch\BranchId;
use RuntimeException;

/**
 * Raised when a roster request violates a rule that spans more than one
 * aggregate.
 *
 * Both cases below need something the Staff aggregate cannot see: the branch's
 * state, or which branch another staff record belongs to. The aggregate never
 * reaches across to another root, so these rules — and the exception reporting
 * them — belong to the orchestrator that does have that information.
 *
 * Rules the aggregate CAN enforce alone (name not empty, display order not
 * negative, idempotent activation) stay in the Domain and throw
 * InvalidValueException. A staff member that simply does not exist is reported by
 * StaffNotFoundException from the Domain, not here.
 *
 * Mirrors ServiceValidationException, minus the entries that have no Staff
 * equivalent: there is no currency, and staff names are deliberately not unique.
 */
final class StaffValidationException extends RuntimeException
{
    public static function branchInactive(BranchId $branchId): self
    {
        return new self(
            sprintf('Branch %d is not active and cannot have staff added to it.', $branchId->toInt())
        );
    }

    /**
     * @param list<int> $ids
     */
    public static function staffNotAtBranch(BranchId $branchId, array $ids): self
    {
        return new self(
            sprintf(
                'Staff member(s) %s do not belong to branch %d and cannot be reordered by it.',
                implode(', ', $ids),
                $branchId->toInt()
            )
        );
    }

    /**
     * @param list<int> $ids
     */
    public static function duplicateStaffIds(array $ids): self
    {
        return new self(
            sprintf(
                'A reorder must list each staff member once; %s appeared more than once.',
                implode(', ', $ids)
            )
        );
    }
}
