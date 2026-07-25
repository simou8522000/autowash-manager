<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Staff\Command;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Staff\StaffId;

/**
 * The intent to set the roster's display order for a branch.
 *
 * Positional: the member at index 0 becomes display order 0, and so on. Sending
 * the intended sequence rather than individual moves makes the operation
 * idempotent and free of the off-by-one errors that "move up" / "move down"
 * commands invite.
 *
 * The branch is carried so the service can prove every id belongs to it — a
 * reorder must never be able to touch another branch's roster.
 */
final readonly class ReorderStaff
{
    /**
     * @param list<StaffId> $orderedIds
     */
    public function __construct(
        public BranchId $branchId,
        public array $orderedIds,
    ) {
    }
}
