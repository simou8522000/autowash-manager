<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch;

/**
 * Whether a branch is currently trading.
 *
 * There is deliberately no Deleted case. A branch with historical bookings
 * cannot be removed without either orphaning or destroying revenue records, so
 * the model offers no way to express it. Inactive hides the branch from booking
 * flows while every past appointment, customer and payment stays intact and
 * reportable.
 */
enum BranchStatus: string
{
    case Active   = 'active';
    case Inactive = 'inactive';

    /**
     * Whether the branch may accept new bookings.
     *
     * Expressed as a question about capability rather than a comparison against
     * a case, so the rule lives in one place when further states arrive.
     */
    public function acceptsBookings(): bool
    {
        return self::Active === $this;
    }

    public function isActive(): bool
    {
        return self::Active === $this;
    }
}
