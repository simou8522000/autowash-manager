<?php

declare(strict_types=1);

namespace AutoWashManager\Application\WashBay\Command;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\WashBay\WashBayId;

/**
 * The intent to set the display order of a branch's bays.
 *
 * Positional: the bay at index 0 becomes display order 0, and so on. Sending the
 * intended sequence rather than individual moves makes the operation idempotent
 * and free of the off-by-one errors that "move up" / "move down" commands invite.
 *
 * The branch is carried so the service can prove every id belongs to it — a
 * reorder must never be able to touch another branch's bays.
 *
 * This is display order only: where a bay appears in a list. It says nothing
 * about the order work is done in.
 */
final readonly class ReorderWashBays
{
    /**
     * @param list<WashBayId> $orderedIds
     */
    public function __construct(
        public BranchId $branchId,
        public array $orderedIds,
    ) {
    }
}
