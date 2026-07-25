<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Staff;

use AutoWashManager\Domain\Shared\AbstractId;

/**
 * Identifier for a staff member.
 *
 * Surrogate identity. A person's name is emphatically not identity — two
 * employees may legitimately share one, and people change their names — so the
 * numeric key is what future modules (a booking assignment, a shift) will
 * reference, and it stays stable through every rename.
 */
final readonly class StaffId extends AbstractId
{
    protected static function label(): string
    {
        return 'Staff ID';
    }
}
