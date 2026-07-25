<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Staff\Command;

use AutoWashManager\Domain\Staff\StaffId;

/**
 * The intent to return a former staff member to the roster.
 *
 * Unlike ActivateService, no uniqueness rule is re-checked on the way back in:
 * staff names are not unique, so nothing can have been "taken" while this person
 * was off the roster. A rehire is simply activate() again.
 */
final readonly class ActivateStaff
{
    public function __construct(
        public StaffId $staffId,
    ) {
    }
}
