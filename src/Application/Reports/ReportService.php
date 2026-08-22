<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Reports;

use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Reporting\CustomerLifetimeStats;
use AutoWashManager\Domain\Reporting\CustomerRevenue;
use AutoWashManager\Domain\Reporting\PeriodRevenue;
use AutoWashManager\Domain\Reporting\ReportingRepositoryInterface;
use AutoWashManager\Domain\Reporting\ReportPeriod;
use AutoWashManager\Domain\Reporting\RevenueTotals;
use AutoWashManager\Domain\Reporting\ServiceRevenue;
use AutoWashManager\Domain\Reporting\StatusCounts;
use AutoWashManager\Domain\Shared\DateRange;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Application service for reporting.
 *
 * ORCHESTRATION ONLY, and read-only. It takes a Branch and either an explicit
 * range or a clock, turns the branch's timezone and currency into the arguments
 * the reporting repository expects, and returns the repository's read models. It
 * computes nothing itself — every sum, count and grouping happens in SQL, because
 * a report over a month must never become a month of objects in PHP.
 *
 * IT DEPENDS ON ReportingRepositoryInterface DIRECTLY. Unlike DashboardService,
 * which composes other application services, this one has no application service
 * to compose — its reads are new aggregation queries that live only on the
 * reporting repository. Depending on that Domain contract is the correct
 * relationship: an application service standing in front of a repository is the
 * ordinary shape (BookingService does the same). It never touches Infrastructure
 * or wpdb, and it holds no WordPress and no formatting.
 *
 * THE BRANCH SUPPLIES TWO THINGS THE REPOSITORY NEEDS. Its CURRENCY, so every
 * Money returned is denominated correctly and an empty result still knows what
 * zero it is; and its TIMEZONE, so "today" and "this month" mean the branch's
 * local day and month. This service is the one place that timezone boundary is
 * crossed: it converts local period bounds to UTC before the range reaches the
 * repository, so range totals are exact. Per-period buckets within a series
 * remain UTC calendar buckets, a limitation owned by the repository and documented
 * on ReportPeriod.
 *
 * NO CLOCK IS STORED. $now is injected per call, defaulting to the system clock
 * normalised to UTC — the same shape BookingService and DashboardService use — so
 * the period boundaries are testable without touching real time.
 */
final class ReportService
{
    private const DEFAULT_TOP_LIMIT = 10;

    public function __construct(
        private readonly ReportingRepositoryInterface $reports,
    ) {
    }

    /**
     * Completed-booking revenue for an explicit UTC range.
     */
    public function revenueSummary(Branch $branch, DateRange $range): RevenueTotals
    {
        return $this->reports->completedRevenue($branch->requireId(), $range, $branch->currency());
    }

    /**
     * Completed-booking revenue for the branch's local day containing $now.
     */
    public function revenueToday(Branch $branch, ?DateTimeImmutable $now = null): RevenueTotals
    {
        return $this->revenueSummary($branch, $this->localDay($branch, $this->now($now)));
    }

    /**
     * Completed-booking revenue for the branch's local calendar month containing
     * $now.
     */
    public function revenueThisMonth(Branch $branch, ?DateTimeImmutable $now = null): RevenueTotals
    {
        return $this->revenueSummary($branch, $this->localMonth($branch, $this->now($now)));
    }

    /**
     * The status breakdown for an explicit UTC range — completed vs cancelled vs
     * no-show and the rest, in one pass.
     */
    public function statusBreakdown(Branch $branch, DateRange $range): StatusCounts
    {
        return $this->reports->countsByStatus($branch->requireId(), $range);
    }

    /**
     * Completed revenue per UTC day across the range.
     *
     * @return list<PeriodRevenue>
     */
    public function revenueByDay(Branch $branch, DateRange $range): array
    {
        return $this->reports->completedRevenueByPeriod(
            $branch->requireId(),
            $range,
            $branch->currency(),
            ReportPeriod::Day
        );
    }

    /**
     * Completed revenue per UTC month across the range.
     *
     * @return list<PeriodRevenue>
     */
    public function revenueByMonth(Branch $branch, DateRange $range): array
    {
        return $this->reports->completedRevenueByPeriod(
            $branch->requireId(),
            $range,
            $branch->currency(),
            ReportPeriod::Month
        );
    }

    /**
     * The top services by completed revenue in the range.
     *
     * @return list<ServiceRevenue>
     */
    public function topServices(Branch $branch, DateRange $range, int $limit = self::DEFAULT_TOP_LIMIT): array
    {
        return $this->reports->topServices($branch->requireId(), $range, $branch->currency(), $limit);
    }

    /**
     * The top customers by completed revenue in the range.
     *
     * @return list<CustomerRevenue>
     */
    public function topCustomers(Branch $branch, DateRange $range, int $limit = self::DEFAULT_TOP_LIMIT): array
    {
        return $this->reports->topCustomers($branch->requireId(), $range, $branch->currency(), $limit);
    }

    /**
     * Lifetime figures (visits, total spent, last visit) for the given customers,
     * derived from their completed bookings. Customers with no completed booking
     * are absent from the result.
     *
     * @param list<int> $customerIds
     *
     * @return array<int, CustomerLifetimeStats> Keyed by customer id.
     */
    public function customerLifetimeStats(Branch $branch, array $customerIds): array
    {
        return $this->reports->customerLifetimeStats(
            $branch->requireId(),
            $customerIds,
            $branch->currency()
        );
    }

    /**
     * The share of the branch's customers who are repeat customers, as a whole
     * percentage (0..100). A lifetime health metric, not range-scoped — see the
     * repository method for why.
     */
    public function returningCustomerRate(Branch $branch): int
    {
        return $this->reports->returningCustomerRate($branch->requireId());
    }

    // -----------------------------------------------------------------------
    // Timezone boundary
    // -----------------------------------------------------------------------

    /**
     * The branch-local day containing $now, as a UTC range — midnight to the next
     * midnight in the branch's timezone, converted to UTC so the stored (UTC)
     * timestamps compare correctly.
     */
    private function localDay(Branch $branch, DateTimeImmutable $now): DateRange
    {
        $zone     = $branch->timezone()->toDateTimeZone();
        $localNow = $now->setTimezone($zone);

        $start = new DateTimeImmutable($localNow->format('Y-m-d') . ' 00:00:00', $zone);

        return DateRange::between($start, $start->modify('+1 day'));
    }

    /**
     * The branch-local calendar month containing $now, as a UTC range.
     */
    private function localMonth(Branch $branch, DateTimeImmutable $now): DateRange
    {
        $zone     = $branch->timezone()->toDateTimeZone();
        $localNow = $now->setTimezone($zone);

        $start = new DateTimeImmutable($localNow->format('Y-m') . '-01 00:00:00', $zone);

        return DateRange::between($start, $start->modify('+1 month'));
    }

    private function now(?DateTimeImmutable $now): DateTimeImmutable
    {
        return ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
    }
}
