<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Reporting;

use AutoWashManager\Domain\Shared\Money;

/**
 * One service's contribution to completed-booking revenue over a range.
 *
 * Grouped by the soft `service_id` carried on every booking line, so a service
 * that was renamed between two bookings still totals as one row — the review's
 * "group by service across a rename." The name is a REPRESENTATIVE snapshot taken
 * from the line rows, not the current catalogue name; Presentation may prefer to
 * show the live catalogue name instead, but the snapshot is what the booking was
 * actually taken under and needs no extra lookup.
 *
 * `bookings` is the number of distinct bookings the service appeared on;
 * `quantity` is the total units sold; `revenue` is the sum of line totals
 * (unit price × quantity), in the branch's currency.
 */
final readonly class ServiceRevenue
{
    public function __construct(
        public int $serviceId,
        public string $name,
        public int $bookings,
        public int $quantity,
        public Money $revenue,
    ) {
    }
}
