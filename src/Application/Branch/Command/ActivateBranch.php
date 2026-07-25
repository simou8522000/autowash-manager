<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Branch\Command;

use AutoWashManager\Domain\Branch\BranchId;

/**
 * The intent to return a branch to trading.
 *
 * Unlike its counterpart this can never be refused: nothing about an
 * installation is made worse by having another active location. Activating an
 * already-active branch is a no-op that records nothing.
 */
final readonly class ActivateBranch
{
    public function __construct(
        public BranchId $branchId,
    ) {
    }
}
