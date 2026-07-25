<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Reporting;

use AutoWashManager\Domain\Shared\Money;

/**
 * The completed-booking revenue for one branch over one range.
 *
 * A read model, not an aggregate: it is produced by a single aggregation query
 * and carries no behaviour beyond holding its three figures. It exists so a
 * revenue read has a typed shape rather than a bare array.
 *
 * REVENUE MEANS COMPLETED BOOKING VALUE. There is no payment concept in the
 * system, so this is the value of work delivered — the sum of `total_minor_units`
 * over Completed bookings — not money received. Cancelled and no-show bookings
 * carry a value too, but no work happened, so they are excluded from every figure
 * here and counted separately in StatusCounts.
 *
 * The money is in the branch's currency. A branch is single-currency (its
 * services are priced in it and its currency cannot change once bookings exist),
 * so summing within a branch is always valid; summing ACROSS branches is not, and
 * this type is never produced for more than one branch at a time.
 */
final readonly class RevenueTotals
{
    public function __construct(
        public int $completedCount,
        public Money $completedRevenue,
        public Money $averageValue,
    ) {
    }

    /**
     * An empty result — no completed bookings in the range — carrying zero in the
     * branch's currency so a caller never has to guess the currency of nothing.
     */
    public static function empty(Money $zero): self
    {
        return new self(0, $zero, $zero);
    }
}
