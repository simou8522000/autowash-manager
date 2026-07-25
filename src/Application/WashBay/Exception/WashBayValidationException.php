<?php

declare(strict_types=1);

namespace AutoWashManager\Application\WashBay\Exception;

use AutoWashManager\Domain\Branch\BranchId;
use RuntimeException;

/**
 * Raised when a wash bay request violates a rule that spans more than one
 * aggregate.
 *
 * WHY THIS LIVES IN APPLICATION, NOT DOMAIN. Every rule below needs something the
 * WashBay aggregate cannot see: the branch's state, or the other bays at that
 * branch. The aggregate never reaches across to another root, so these rules —
 * and the exception reporting them — belong to the orchestrator that does have
 * that information.
 *
 * Rules the aggregate CAN enforce alone (label not empty, display order not
 * negative, idempotent activation) stay in the Domain and throw
 * InvalidValueException. A bay that simply does not exist is reported by
 * WashBayNotFoundException from the Domain, not here.
 *
 * Mirrors ServiceValidationException, minus the entries that have no wash bay
 * equivalent: a bay carries no price and therefore no currency rule.
 */
final class WashBayValidationException extends RuntimeException
{
    public static function branchInactive(BranchId $branchId): self
    {
        return new self(
            sprintf('Branch %d is not active and cannot have wash bays added to it.', $branchId->toInt())
        );
    }

    public static function duplicateActiveName(BranchId $branchId, string $name): self
    {
        return new self(
            sprintf(
                'An active wash bay named "%s" already exists at branch %d. Decommission it first, or '
                . 'choose another name.',
                $name,
                $branchId->toInt()
            )
        );
    }

    /**
     * @param list<int> $ids
     */
    public static function washBaysNotAtBranch(BranchId $branchId, array $ids): self
    {
        return new self(
            sprintf(
                'Wash bay(s) %s do not belong to branch %d and cannot be reordered by it.',
                implode(', ', $ids),
                $branchId->toInt()
            )
        );
    }

    /**
     * @param list<int> $ids
     */
    public static function duplicateWashBayIds(array $ids): self
    {
        return new self(
            sprintf(
                'A reorder must list each wash bay once; %s appeared more than once.',
                implode(', ', $ids)
            )
        );
    }
}
