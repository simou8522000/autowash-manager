<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Staff;

/**
 * Whether a staff member is on the branch's active roster.
 *
 * A SIMPLE TOGGLE, NOT A STATE MACHINE. Like ServiceStatus and unlike
 * BookingStatus, there is no ordered progression and no illegal transition: a
 * person moves between Active and Inactive freely and in either direction. That
 * is why this enum carries no transition table and the aggregate needs no
 * transition exception.
 *
 * No Deleted case (ADR-018). A staff member accumulates history — and will
 * accumulate booking assignments once that module exists — so removing the record
 * would strand it. Inactive takes them off the roster (they left, or they are on
 * extended leave) while the record and its history survive.
 *
 * Status is deliberately NOT an employment or scheduling concept. It answers only
 * "is this person on the roster?". Shifts, working hours, leave and availability
 * belong to a future module and must not be inferred from this flag.
 */
enum StaffStatus: string
{
    case Active   = 'active';
    case Inactive = 'inactive';

    public function isActive(): bool
    {
        return self::Active === $this;
    }
}
