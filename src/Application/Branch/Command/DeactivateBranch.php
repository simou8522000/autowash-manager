<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Branch\Command;

use AutoWashManager\Domain\Branch\BranchId;

/**
 * The intent to stop a branch trading.
 *
 * This is the only removal there is (ADR-018): the branch and every customer,
 * vehicle and booking that references it survive.
 *
 * IT CAN BE REFUSED. The aggregate will not deactivate the default branch —
 * an installation with no active branch can neither take a booking nor render a
 * sensible screen, and a single-location operator would have no obvious route
 * back. The Presentation layer surfaces that refusal as a message rather than
 * pre-empting it, so the rule lives in one place.
 */
final readonly class DeactivateBranch
{
    public function __construct(
        public BranchId $branchId,
    ) {
    }
}
