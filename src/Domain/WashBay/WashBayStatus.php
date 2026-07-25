<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\WashBay;

/**
 * Whether a wash bay is part of the branch's usable capacity.
 *
 * A SIMPLE TOGGLE, NOT A STATE MACHINE. Like ServiceStatus and StaffStatus, and
 * unlike BookingStatus, there is no ordered progression and no illegal
 * transition: a bay moves between Active and Inactive freely and in either
 * direction. That is why this enum carries no transition table and the aggregate
 * needs no transition exception.
 *
 * THERE IS DELIBERATELY NO "UnderMaintenance" CASE. Being out of service is
 * almost always a time-bounded fact — out until Tuesday, closed for resurfacing
 * next week — and a flag cannot express a window. Modelling it here would give
 * the answer "is this bay usable?" no date to answer for, and the first real
 * requirement (a booking next month must still be placeable in a bay that is shut
 * today) would break it. Availability windows belong to the Calendar/Scheduling
 * module, where a date range is a first-class concept.
 *
 * Inactive therefore means the bay is out of the branch's capacity for the
 * foreseeable future: decommissioned, demolished, or shut indefinitely. There is
 * no Deleted case (ADR-018) — a bay accumulates history, and once assignment
 * exists it will accumulate bookings, so removing the record would strand them.
 */
enum WashBayStatus: string
{
    case Active   = 'active';
    case Inactive = 'inactive';

    public function isActive(): bool
    {
        return self::Active === $this;
    }
}
