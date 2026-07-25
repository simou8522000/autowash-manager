<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Staff\Command;

use AutoWashManager\Domain\Staff\StaffId;

/**
 * The intent to take a person off the roster.
 *
 * This is the only removal there is (ADR-018): the record and its history
 * survive. The command says nothing about why — resignation, dismissal and
 * extended leave are employment concerns belonging to a future module, not to a
 * roster flag.
 */
final readonly class DeactivateStaff
{
    public function __construct(
        public StaffId $staffId,
    ) {
    }
}
