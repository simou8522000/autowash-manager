<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle\Exception;

use AutoWashManager\Domain\Branch\BranchId;
use RuntimeException;

/**
 * Raised when a vehicle cannot be transferred to the requested owner.
 *
 * The only structural reason in v1 is a cross-branch transfer: a vehicle belongs
 * to one branch and its owner belongs to the same branch, so a new owner at a
 * different branch would break that invariant. Cross-branch moves are out of
 * scope for v1 (the vehicle would be re-registered under the new branch), so the
 * aggregate refuses them rather than silently moving the branch.
 */
final class OwnershipTransferException extends RuntimeException
{
    public static function differentBranch(BranchId $vehicleBranch, BranchId $newOwnerBranch): self
    {
        return new self(
            sprintf(
                'Cannot transfer a vehicle from branch %d to an owner at branch %d. '
                . 'A vehicle and its owner must share a branch; register the vehicle at the '
                . 'new branch instead.',
                $vehicleBranch->toInt(),
                $newOwnerBranch->toInt()
            )
        );
    }
}
