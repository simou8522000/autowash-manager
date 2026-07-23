<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Customer;

/**
 * Whether a customer is on the branch's active roster.
 *
 * As with BranchStatus, there is deliberately no Deleted case (ADR-018). A
 * customer accumulates vehicles, bookings and payment history; removing them
 * would orphan or destroy those records. Inactive hides the customer from
 * day-to-day flows while everything they are attached to survives.
 *
 * Legal erasure (GDPR) is a separate, deliberate anonymisation flow in a future
 * phase — the deletion of personal data while financial records are preserved —
 * and must never be conflated with deactivation.
 */
enum CustomerStatus: string
{
    case Active   = 'active';
    case Inactive = 'inactive';

    /**
     * Whether the customer may be attached to a new booking.
     *
     * Expressed as a capability rather than a comparison so the rule lives in
     * one place if further states are ever added.
     */
    public function canMakeBookings(): bool
    {
        return self::Active === $this;
    }

    public function isActive(): bool
    {
        return self::Active === $this;
    }
}
