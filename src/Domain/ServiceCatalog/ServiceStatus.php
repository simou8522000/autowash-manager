<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\ServiceCatalog;

/**
 * Whether a service is on the branch's bookable catalogue.
 *
 * A SIMPLE TOGGLE, NOT A STATE MACHINE. Unlike BookingStatus, there is no ordered
 * progression here and no illegal transition: a service moves between Active and
 * Inactive freely and in either direction. That is why this enum carries no
 * transition table and why the aggregate needs no transition exception — a
 * service has a lifecycle, but not a workflow.
 *
 * No Deleted case (ADR-018). A service accrues booking lines that snapshot its
 * name and price; removing it would strand every historical reference. Inactive
 * takes it off the bookable list while its record and its history survive.
 *
 * Distinct from visibility. Status answers "may this be booked at all?";
 * `isPublic` on the aggregate answers "by whom?". An internal service — a
 * warranty rewash, a staff vehicle — is Active and bookable by staff while never
 * appearing on a customer-facing form. Collapsing the two would force retiring a
 * service in order to hide it.
 */
enum ServiceStatus: string
{
    case Active   = 'active';
    case Inactive = 'inactive';

    public function isActive(): bool
    {
        return self::Active === $this;
    }
}
