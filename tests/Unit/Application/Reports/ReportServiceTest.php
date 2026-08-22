<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Reports;

use AutoWashManager\Application\Reports\ReportService;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Reporting\ReportPeriod;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Timezone;
use AutoWashManager\Tests\Unit\Application\Reports\Support\FakeReportingRepository;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * ReportService's own responsibility: translating a branch's timezone and
 * currency into the range, currency and period the reporting repository receives.
 *
 * It does no arithmetic — the repository aggregates in SQL — so what is asserted
 * here is the translation: that "today" and "this month" become the branch's
 * local period converted to UTC, that the branch's currency travels with every
 * money query, and that the branch id scopes every call. The SQL correctness of
 * the aggregation itself is the integration suite's job.
 *
 * @covers \AutoWashManager\Application\Reports\ReportService
 */
final class ReportServiceTest extends TestCase
{
    private ReportService $service;
    private FakeReportingRepository $reports;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reports = new FakeReportingRepository();
        $this->service = new ReportService($this->reports);
    }

    // ---------------------------------------------------------------------
    // Timezone boundary
    // ---------------------------------------------------------------------

    public function testTodayIsTheBranchsLocalDayConvertedToUtc(): void
    {
        // 08:00 UTC on 1 Aug is 11:00 in Riyadh (UTC+3). The branch's local day is
        // 1 Aug 00:00–24:00 Riyadh, which is 31 Jul 21:00 UTC to 1 Aug 21:00 UTC.
        $this->service->revenueToday($this->riyadhBranch(), $this->at('2026-08-01 08:00:00'));

        $this->assertNotNull($this->reports->lastRange);
        $this->assertSame('2026-07-31 21:00:00', $this->reports->lastRange->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-01 21:00:00', $this->reports->lastRange->end->format('Y-m-d H:i:s'));
    }

    public function testTodayForAUtcBranchNeedsNoShift(): void
    {
        $this->service->revenueToday($this->utcBranch(), $this->at('2026-08-01 08:00:00'));

        $this->assertNotNull($this->reports->lastRange);
        $this->assertSame('2026-08-01 00:00:00', $this->reports->lastRange->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-02 00:00:00', $this->reports->lastRange->end->format('Y-m-d H:i:s'));
    }

    public function testTheLocalDayIsChosenByBranchTimeNotUtcTime(): void
    {
        // 22:00 UTC on 1 Aug is 01:00 on 2 Aug in Riyadh — so the branch's "today"
        // is 2 Aug locally, not 1 Aug.
        $this->service->revenueToday($this->riyadhBranch(), $this->at('2026-08-01 22:00:00'));

        $this->assertNotNull($this->reports->lastRange);
        $this->assertSame('2026-08-01 21:00:00', $this->reports->lastRange->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-02 21:00:00', $this->reports->lastRange->end->format('Y-m-d H:i:s'));
    }

    public function testThisMonthIsTheBranchsLocalMonthConvertedToUtc(): void
    {
        // Local August in Riyadh: 1 Aug 00:00 Riyadh = 31 Jul 21:00 UTC, to
        // 1 Sep 00:00 Riyadh = 31 Aug 21:00 UTC.
        $this->service->revenueThisMonth($this->riyadhBranch(), $this->at('2026-08-15 12:00:00'));

        $this->assertNotNull($this->reports->lastRange);
        $this->assertSame('2026-07-31 21:00:00', $this->reports->lastRange->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-31 21:00:00', $this->reports->lastRange->end->format('Y-m-d H:i:s'));
    }

    public function testMonthMembershipIsDecidedInBranchTime(): void
    {
        // 31 Jul 22:00 UTC is 1 Aug 01:00 Riyadh — locally August, so "this month"
        // is August, not July.
        $this->service->revenueThisMonth($this->riyadhBranch(), $this->at('2026-07-31 22:00:00'));

        $this->assertNotNull($this->reports->lastRange);
        $this->assertSame('2026-07-31 21:00:00', $this->reports->lastRange->start->format('Y-m-d H:i:s'));
    }

    // ---------------------------------------------------------------------
    // Currency
    // ---------------------------------------------------------------------

    public function testTheBranchCurrencyTravelsWithEveryMoneyQuery(): void
    {
        $range = $this->range();

        $this->service->revenueSummary($this->riyadhBranch(), $range);
        $this->assertSame('SAR', $this->reports->lastCurrency?->code);

        $this->service->revenueByDay($this->utcBranch(), $range);
        $this->assertSame('JPY', $this->reports->lastCurrency?->code);
    }

    public function testTheReturnedMoneyIsInTheBranchCurrency(): void
    {
        $summary = $this->service->revenueSummary($this->riyadhBranch(), $this->range());

        $this->assertSame('SAR', $summary->completedRevenue->currency->code);
        $this->assertSame(9000, $summary->completedRevenue->minorUnits);
        $this->assertSame('SAR', $summary->averageValue->currency->code);
    }

    // ---------------------------------------------------------------------
    // Branch scoping and delegation
    // ---------------------------------------------------------------------

    public function testEveryQueryIsScopedToTheBranch(): void
    {
        $range  = $this->range();
        $branch = $this->riyadhBranch();

        $this->service->revenueSummary($branch, $range);
        $this->assertSame(1, $this->reports->lastBranchId?->toInt());

        $this->service->statusBreakdown($branch, $range);
        $this->assertSame(1, $this->reports->lastBranchId?->toInt());

        $this->service->topServices($branch, $range);
        $this->assertSame(1, $this->reports->lastBranchId?->toInt());
    }

    public function testRevenueByDayAndMonthPassTheRightPeriod(): void
    {
        $range  = $this->range();
        $branch = $this->riyadhBranch();

        $this->service->revenueByDay($branch, $range);
        $this->assertSame(ReportPeriod::Day, $this->reports->lastPeriod);

        $this->service->revenueByMonth($branch, $range);
        $this->assertSame(ReportPeriod::Month, $this->reports->lastPeriod);
    }

    public function testTheStatusBreakdownIsPassedThrough(): void
    {
        $counts = $this->service->statusBreakdown($this->riyadhBranch(), $this->range());

        $this->assertSame(3, $counts->completed);
        $this->assertSame(15, $counts->total());
    }

    public function testTopListsDefaultToTenAndHonourAnExplicitLimit(): void
    {
        $range  = $this->range();
        $branch = $this->riyadhBranch();

        $this->service->topServices($branch, $range);
        $this->assertSame(10, $this->reports->lastLimit);

        $this->service->topCustomers($branch, $range, 3);
        $this->assertSame(3, $this->reports->lastLimit);
    }

    public function testAnExplicitRangeIsPassedThroughUnchanged(): void
    {
        $range = $this->range();

        $this->service->revenueSummary($this->riyadhBranch(), $range);

        $this->assertSame($range, $this->reports->lastRange);
    }

    public function testReturningCustomerRateIsScopedToTheBranchAndPassedThrough(): void
    {
        $this->reports->returningRate = 73;

        $rate = $this->service->returningCustomerRate($this->riyadhBranch());

        $this->assertSame(73, $rate);
        $this->assertNotNull($this->reports->lastBranchId);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function at(string $utc): DateTimeImmutable
    {
        return new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    }

    private function range(): DateRange
    {
        return DateRange::between($this->at('2026-08-01 00:00:00'), $this->at('2026-08-31 23:59:59'));
    }

    private function riyadhBranch(): Branch
    {
        return $this->branch(1, 'Asia/Riyadh', 'SAR');
    }

    private function utcBranch(): Branch
    {
        return $this->branch(2, 'UTC', 'JPY');
    }

    private function branch(int $id, string $timezone, string $currency): Branch
    {
        $branch = Branch::create(
            slug: Slug::fromString('branch-' . $id),
            name: 'Branch ' . $id,
            timezone: Timezone::fromString($timezone),
            currency: Currency::fromCode($currency),
        );
        $branch->assignId(BranchId::fromInt($id));

        return $branch;
    }
}
