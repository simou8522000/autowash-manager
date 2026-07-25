<?php

declare(strict_types=1);

namespace AutoWashManager\Application\WashBay\Command;

use AutoWashManager\Domain\WashBay\WashBayId;

/**
 * The intent to return a bay to the branch's capacity.
 *
 * Unlike ActivateStaff, and exactly like ActivateService, this can be refused:
 * another bay may have taken the label while this one was out of service, and two
 * active bays sharing a label would make the choice between them meaningless. The
 * service re-checks the rule before letting the bay back in.
 */
final readonly class ActivateWashBay
{
    public function __construct(
        public WashBayId $washBayId,
    ) {
    }
}
