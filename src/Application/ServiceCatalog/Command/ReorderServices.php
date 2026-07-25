<?php

declare(strict_types=1);

namespace AutoWashManager\Application\ServiceCatalog\Command;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;

/**
 * The intent to set the catalogue's display order for a branch.
 *
 * The list is positional: the service at index 0 becomes display order 0, and so
 * on. Sending the intended sequence rather than individual moves makes the
 * operation idempotent and free of the off-by-one errors that "move up" / "move
 * down" commands invite.
 *
 * The branch is carried so the service can prove every id belongs to it — a
 * reorder must never be able to touch another branch's catalogue.
 */
final readonly class ReorderServices
{
    /**
     * @param list<ServiceId> $orderedIds
     */
    public function __construct(
        public BranchId $branchId,
        public array $orderedIds,
    ) {
    }
}
