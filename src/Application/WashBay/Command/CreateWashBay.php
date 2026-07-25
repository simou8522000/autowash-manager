<?php

declare(strict_types=1);

namespace AutoWashManager\Application\WashBay\Command;

use AutoWashManager\Domain\Branch\BranchId;

/**
 * The intent to add a wash bay to a branch.
 *
 * The branch is supplied rather than derived: a bay belongs to a branch directly,
 * with no parent aggregate to infer it from — the same shape as CreateService and
 * CreateStaff.
 *
 * Carries Domain value objects, not raw strings, for everything that has one. The
 * label stays a plain string because normalisation is the aggregate's business,
 * and the uniqueness rule must be checked against the normalised result rather
 * than against whatever was typed.
 */
final readonly class CreateWashBay
{
    public function __construct(
        public BranchId $branchId,
        public string $name,
        public int $displayOrder = 0,
    ) {
    }
}
