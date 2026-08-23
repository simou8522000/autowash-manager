<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Reporting;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\DateRange;

/**
 * Read-only contract for aggregated reporting queries.
 *
 * SEPARATE FROM BookingRepositoryInterface ON PURPOSE. The booking repository
 * loads and saves whole aggregates; this one never returns a Booking at all. It
 * answers questions ABOUT many bookings — sums, counts, groupings — and returns
 * primitives and small read models. Keeping analytics out of the aggregate
 * repository stops that contract from growing a second, incompatible personality.
 *
 * EVERYTHING IS AGGREGATED IN SQL. Not one method returns rows to be summed or
 * grouped in PHP: the point of this layer is that a month of bookings becomes a
 * handful of numbers at the database, never thousands of objects in memory. Each
 * method is one indexed query.
 *
 * EVERYTHING IS BRANCH-SCOPED. Every method takes a BranchId and filters by it.
 * Money is only meaningful within a branch — a branch is single-currency, and
 * summing across branches would add different currencies — so a Currency is
 * passed in and every Money returned is denominated in it. There is deliberately
 * no cross-branch aggregation on this contract.
 *
 * REVENUE IS COMPLETED-ONLY. Every monetary figure sums `total_minor_units` over
 * Completed bookings and nothing else. Scheduled and in-progress value is not yet
 * realised; cancelled and no-show value never will be. Those appear only as
 * counts, through countsByStatus().
 *
 * The DateRange bounds are UTC (the stored `scheduled_start` is UTC). A caller
 * reporting on a branch-local day or month converts those local bounds to UTC
 * before calling — so the RANGE is exact — while any per-period buckets a series
 * returns are UTC calendar buckets (see ReportPeriod).
 */
interface ReportingRepositoryInterface
{
    /**
     * Completed-booking count, total value and average value for the range.
     *
     * One query. An empty range yields zero counts and zero money in the given
     * currency, never null.
     */
    public function completedRevenue(BranchId $branchId, DateRange $range, Currency $currency): RevenueTotals;

    /**
     * How many bookings fell in each status in the range, counted in one pass.
     *
     * All statuses, not only Completed: this is the breakdown behind
     * completed-vs-cancelled and the no-show rate.
     */
    public function countsByStatus(BranchId $branchId, DateRange $range): StatusCounts;

    /**
     * Completed revenue bucketed by UTC day or month across the range, ordered by
     * bucket ascending.
     *
     * Buckets with no completed bookings are absent rather than zero-filled — a
     * gap the caller fills if a continuous axis is wanted, because only the caller
     * knows which buckets the range should contain.
     *
     * @return list<PeriodRevenue>
     */
    public function completedRevenueByPeriod(
        BranchId $branchId,
        DateRange $range,
        Currency $currency,
        ReportPeriod $period,
    ): array;

    /**
     * The services contributing the most completed revenue in the range, grouped
     * by soft service id, highest first, capped at $limit.
     *
     * @return list<ServiceRevenue>
     */
    public function topServices(BranchId $branchId, DateRange $range, Currency $currency, int $limit): array;

    /**
     * The customers contributing the most completed revenue in the range, highest
     * first, capped at $limit.
     *
     * @return list<CustomerRevenue>
     */
    public function topCustomers(BranchId $branchId, DateRange $range, Currency $currency, int $limit): array;

    /**
     * Lifetime figures (visits, total spent, last visit) for the given customers
     * of a branch, derived from their completed bookings. Customers with no
     * completed booking are simply absent from the result.
     *
     * @param list<int> $customerIds
     *
     * @return array<int, CustomerLifetimeStats> Keyed by customer id.
     */
    public function customerLifetimeStats(BranchId $branchId, array $customerIds, Currency $currency): array;

    /**
     * The share of a branch's customers who are repeat customers, as a whole
     * percentage (0..100).
     *
     * Measured over completed bookings for the whole life of the branch: of the
     * customers who have ever completed a wash, what fraction have completed more
     * than one. It is a health metric, so it is deliberately not range-scoped — a
     * single day is too small a window for a repeat-rate to mean anything. Returns
     * 0 when no customer has a completed booking yet.
     */
    public function returningCustomerRate(BranchId $branchId): int;
}
