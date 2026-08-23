<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Reporting;

use AutoWashManager\Core\Event\DeferringEventDispatcher;
use AutoWashManager\Database\Transaction\TransactionManager;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Reporting\ReportPeriod;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Infrastructure\Persistence\Booking\BookingMapper;
use AutoWashManager\Infrastructure\Persistence\Booking\WpdbBookingRepository;
use AutoWashManager\Infrastructure\Persistence\Reporting\WpdbReportingRepository;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Integration tests for the reporting repository over real SQL.
 *
 * The whole point of this suite is that the aggregation is CORRECT in the
 * database — completed-only revenue, status grouping, day/month bucketing, the
 * two-table top-services join, branch isolation, currency — because that
 * correctness lives in SQL a fake cannot exercise. Bookings are seeded through the
 * real booking repository, so `total_minor_units` and the line rows are written
 * exactly as production writes them.
 *
 * The SQL runs against SQLite here; every expression it uses (SUM, AVG, ROUND,
 * COALESCE, SUBSTR, MAX, COUNT(DISTINCT), GROUP BY) is shared with MySQL, so the
 * behaviour asserted is the behaviour production gets.
 *
 * @covers \AutoWashManager\Infrastructure\Persistence\Reporting\WpdbReportingRepository
 */
final class WpdbReportingRepositoryIntegrationTest extends IntegrationTestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;

    private WpdbReportingRepository $reports;
    private WpdbBookingRepository $bookings;
    private int $nextReference = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $logger    = new NullLogger();
        $deferring = new DeferringEventDispatcher(new RecordingDispatcher());

        $this->bookings = new WpdbBookingRepository(
            $this->wpdb,
            $logger,
            new BookingMapper(),
            $deferring,
            new TransactionManager($this->wpdb, $deferring, $logger),
        );

        $this->reports = new WpdbReportingRepository($this->wpdb, $logger);
    }

    // ---------------------------------------------------------------------
    // Revenue — completed only
    // ---------------------------------------------------------------------

    public function testRevenueSumsCompletedBookingsOnly(): void
    {
        $this->seedCompleted('2026-08-01 09:00:00', [$this->line(minorUnits: 5000)]);
        $this->seedCompleted('2026-08-01 10:00:00', [$this->line(minorUnits: 3000)]);
        // These must NOT contribute a single unit of revenue.
        $this->seedCancelled('2026-08-01 11:00:00', [$this->line(minorUnits: 9999)]);
        $this->seedNoShow('2026-08-01 12:00:00', [$this->line(minorUnits: 8888)]);
        $this->seedScheduled('2026-08-01 13:00:00', [$this->line(minorUnits: 7777)]);

        $totals = $this->reports->completedRevenue(
            BranchId::fromInt(self::BRANCH),
            $this->augustUtc(),
            $this->sar()
        );

        $this->assertSame(2, $totals->completedCount);
        $this->assertSame(8000, $totals->completedRevenue->minorUnits);
        $this->assertSame(4000, $totals->averageValue->minorUnits);
        $this->assertSame('SAR', $totals->completedRevenue->currency->code);
    }

    public function testRevenueIsZeroWhenNothingIsCompleted(): void
    {
        $this->seedScheduled('2026-08-01 09:00:00', [$this->line(minorUnits: 5000)]);

        $totals = $this->reports->completedRevenue(
            BranchId::fromInt(self::BRANCH),
            $this->augustUtc(),
            $this->sar()
        );

        $this->assertSame(0, $totals->completedCount);
        $this->assertSame(0, $totals->completedRevenue->minorUnits);
        $this->assertSame(0, $totals->averageValue->minorUnits);
        $this->assertSame('SAR', $totals->completedRevenue->currency->code);
    }

    public function testARevenueSumMatchesTheLineTotals(): void
    {
        // The parent total_minor_units must equal the sum of its line totals, so
        // a two-line completed booking is revenue 5000*2 + 1500 = 11500.
        $this->seedCompleted('2026-08-01 09:00:00', [
            $this->line(minorUnits: 5000, quantity: 2),
            $this->line(serviceId: 2, name: 'Wax', minorUnits: 1500),
        ]);

        $totals = $this->reports->completedRevenue(
            BranchId::fromInt(self::BRANCH),
            $this->augustUtc(),
            $this->sar()
        );

        $this->assertSame(11500, $totals->completedRevenue->minorUnits);
    }

    // ---------------------------------------------------------------------
    // Status grouping
    // ---------------------------------------------------------------------

    public function testStatusCountsAreGroupedInOnePass(): void
    {
        $this->seedCompleted('2026-08-01 09:00:00');
        $this->seedCompleted('2026-08-01 10:00:00');
        $this->seedCancelled('2026-08-01 11:00:00');
        $this->seedNoShow('2026-08-01 12:00:00');
        $this->seedScheduled('2026-08-01 13:00:00');

        $counts = $this->reports->countsByStatus(BranchId::fromInt(self::BRANCH), $this->augustUtc());

        $this->assertSame(2, $counts->completed);
        $this->assertSame(1, $counts->cancelled);
        $this->assertSame(1, $counts->noShow);
        $this->assertSame(1, $counts->scheduled);
        $this->assertSame(0, $counts->inProgress);
        $this->assertSame(5, $counts->total());
    }

    // ---------------------------------------------------------------------
    // Day / month bucketing
    // ---------------------------------------------------------------------

    public function testRevenueIsBucketedByDay(): void
    {
        $this->seedCompleted('2026-08-01 09:00:00', [$this->line(minorUnits: 5000)]);
        $this->seedCompleted('2026-08-01 15:00:00', [$this->line(minorUnits: 2000)]);
        $this->seedCompleted('2026-08-03 09:00:00', [$this->line(minorUnits: 1000)]);

        $series = $this->reports->completedRevenueByPeriod(
            BranchId::fromInt(self::BRANCH),
            $this->augustUtc(),
            $this->sar(),
            ReportPeriod::Day
        );

        $this->assertCount(2, $series);
        $this->assertSame('2026-08-01', $series[0]->bucket);
        $this->assertSame(2, $series[0]->completedCount);
        $this->assertSame(7000, $series[0]->revenue->minorUnits);
        $this->assertSame('2026-08-03', $series[1]->bucket);
        $this->assertSame(1000, $series[1]->revenue->minorUnits);
    }

    public function testRevenueIsBucketedByMonth(): void
    {
        $this->seedCompleted('2026-08-10 09:00:00', [$this->line(minorUnits: 5000)]);
        $this->seedCompleted('2026-09-10 09:00:00', [$this->line(minorUnits: 3000)]);

        $series = $this->reports->completedRevenueByPeriod(
            BranchId::fromInt(self::BRANCH),
            DateRange::between($this->utc('2026-08-01 00:00:00'), $this->utc('2026-10-01 00:00:00')),
            $this->sar(),
            ReportPeriod::Month
        );

        $this->assertCount(2, $series);
        $this->assertSame('2026-08', $series[0]->bucket);
        $this->assertSame(5000, $series[0]->revenue->minorUnits);
        $this->assertSame('2026-09', $series[1]->bucket);
        $this->assertSame(3000, $series[1]->revenue->minorUnits);
    }

    // ---------------------------------------------------------------------
    // Top services (two-table join)
    // ---------------------------------------------------------------------

    public function testTopServicesAggregatesLinesOfCompletedBookings(): void
    {
        // Service 1 across two completed bookings: 5000*1 + 5000*2 = 15000, 3 units,
        // 2 bookings. Service 2 once: 2000. A cancelled booking's lines are ignored.
        $this->seedCompleted('2026-08-01 09:00:00', [$this->line(serviceId: 1, minorUnits: 5000)]);
        $this->seedCompleted('2026-08-02 09:00:00', [
            $this->line(serviceId: 1, minorUnits: 5000, quantity: 2),
            $this->line(serviceId: 2, name: 'Wax', minorUnits: 2000),
        ]);
        $this->seedCancelled('2026-08-03 09:00:00', [$this->line(serviceId: 1, minorUnits: 9999)]);

        $top = $this->reports->topServices(BranchId::fromInt(self::BRANCH), $this->augustUtc(), $this->sar(), 10);

        $this->assertCount(2, $top);
        $this->assertSame(1, $top[0]->serviceId);
        $this->assertSame(15000, $top[0]->revenue->minorUnits);
        $this->assertSame(3, $top[0]->quantity);
        $this->assertSame(2, $top[0]->bookings);
        $this->assertSame(2, $top[1]->serviceId);
        $this->assertSame(2000, $top[1]->revenue->minorUnits);
    }

    public function testTopServicesHonoursTheLimit(): void
    {
        $this->seedCompleted('2026-08-01 09:00:00', [$this->line(serviceId: 1, minorUnits: 5000)]);
        $this->seedCompleted('2026-08-02 09:00:00', [$this->line(serviceId: 2, name: 'Wax', minorUnits: 3000)]);

        $top = $this->reports->topServices(BranchId::fromInt(self::BRANCH), $this->augustUtc(), $this->sar(), 1);

        $this->assertCount(1, $top);
        $this->assertSame(1, $top[0]->serviceId);
    }

    // ---------------------------------------------------------------------
    // Top customers
    // ---------------------------------------------------------------------

    public function testTopCustomersAggregatesCompletedRevenue(): void
    {
        $this->seedCompleted('2026-08-01 09:00:00', [$this->line(minorUnits: 5000)], customerId: 10);
        $this->seedCompleted('2026-08-02 09:00:00', [$this->line(minorUnits: 4000)], customerId: 10);
        $this->seedCompleted('2026-08-03 09:00:00', [$this->line(minorUnits: 3000)], customerId: 11);
        $this->seedCancelled('2026-08-04 09:00:00', [$this->line(minorUnits: 9999)], customerId: 11);

        $top = $this->reports->topCustomers(BranchId::fromInt(self::BRANCH), $this->augustUtc(), $this->sar(), 10);

        $this->assertCount(2, $top);
        $this->assertSame(10, $top[0]->customerId);
        $this->assertSame(9000, $top[0]->revenue->minorUnits);
        $this->assertSame(2, $top[0]->bookings);
        $this->assertSame(11, $top[1]->customerId);
        $this->assertSame(3000, $top[1]->revenue->minorUnits);
    }

    // ---------------------------------------------------------------------
    // Branch isolation
    // ---------------------------------------------------------------------

    public function testAnotherBranchsRevenueIsNotCounted(): void
    {
        $this->seedCompleted('2026-08-01 09:00:00', [$this->line(minorUnits: 5000)], branchId: self::BRANCH);
        $this->seedCompleted('2026-08-01 09:00:00', [$this->line(minorUnits: 9999)], branchId: self::OTHER_BRANCH);

        $totals = $this->reports->completedRevenue(BranchId::fromInt(self::BRANCH), $this->augustUtc(), $this->sar());

        $this->assertSame(5000, $totals->completedRevenue->minorUnits);
        $this->assertSame(1, $totals->completedCount);
    }

    public function testTopServicesAreBranchScoped(): void
    {
        $here  = [$this->line(serviceId: 1, minorUnits: 5000)];
        $there = [$this->line(serviceId: 1, minorUnits: 9999)];
        $this->seedCompleted('2026-08-01 09:00:00', $here, branchId: self::BRANCH);
        $this->seedCompleted('2026-08-01 09:00:00', $there, branchId: self::OTHER_BRANCH);

        $top = $this->reports->topServices(BranchId::fromInt(self::BRANCH), $this->augustUtc(), $this->sar(), 10);

        $this->assertCount(1, $top);
        $this->assertSame(5000, $top[0]->revenue->minorUnits);
    }

    // ---------------------------------------------------------------------
    // Range boundary (timezone-driven, applied as UTC bounds)
    // ---------------------------------------------------------------------

    public function testTheRangeBoundaryIsHalfOpenOnTheStoredUtcTime(): void
    {
        // A completed booking exactly at the range end must be excluded (< end),
        // one exactly at the start included (>= start).
        $this->seedCompleted('2026-08-01 00:00:00', [$this->line(minorUnits: 5000)]);
        $this->seedCompleted('2026-08-02 00:00:00', [$this->line(minorUnits: 3000)]);

        $oneDay = DateRange::between($this->utc('2026-08-01 00:00:00'), $this->utc('2026-08-02 00:00:00'));

        $totals = $this->reports->completedRevenue(BranchId::fromInt(self::BRANCH), $oneDay, $this->sar());

        $this->assertSame(1, $totals->completedCount);
        $this->assertSame(5000, $totals->completedRevenue->minorUnits);
    }

    public function testABranchLocalDayRangeSelectsTheRightUtcBookings(): void
    {
        // A Riyadh (UTC+3) local day of 1 Aug is 31 Jul 21:00 → 1 Aug 21:00 UTC.
        // A booking at 31 Jul 21:30 UTC (00:30 Riyadh, 1 Aug) is IN; one at
        // 1 Aug 21:30 UTC (00:30 Riyadh, 2 Aug) is OUT.
        $this->seedCompleted('2026-07-31 21:30:00', [$this->line(minorUnits: 5000)]);
        $this->seedCompleted('2026-08-01 21:30:00', [$this->line(minorUnits: 3000)]);

        $localDay = DateRange::between($this->utc('2026-07-31 21:00:00'), $this->utc('2026-08-01 21:00:00'));

        $totals = $this->reports->completedRevenue(BranchId::fromInt(self::BRANCH), $localDay, $this->sar());

        $this->assertSame(1, $totals->completedCount);
        $this->assertSame(5000, $totals->completedRevenue->minorUnits);
    }

    // ---------------------------------------------------------------------
    // Currency
    // ---------------------------------------------------------------------

    public function testTheReturnedMoneyCarriesTheGivenCurrency(): void
    {
        $this->seedCompleted('2026-08-01 09:00:00', [$this->line(minorUnits: 5000, currency: 'JPY')]);

        $totals = $this->reports->completedRevenue(
            BranchId::fromInt(self::BRANCH),
            $this->augustUtc(),
            Currency::fromCode('JPY')
        );

        $this->assertSame('JPY', $totals->completedRevenue->currency->code);
        $this->assertSame(5000, $totals->completedRevenue->minorUnits);
    }

    // ---------------------------------------------------------------------
    // Returning-customer rate
    // ---------------------------------------------------------------------

    public function testReturningRateIsTheShareOfRepeatCustomers(): void
    {
        // Customer 10 completes twice (repeat); 11 completes once; 12 only cancels.
        $this->seedCompleted('2026-08-01 09:00:00', customerId: 10);
        $this->seedCompleted('2026-08-05 09:00:00', customerId: 10);
        $this->seedCompleted('2026-08-02 09:00:00', customerId: 11);
        $this->seedCancelled('2026-08-03 09:00:00', customerId: 12);

        // Served = {10, 11}; returning = {10} → 50%.
        $this->assertSame(50, $this->reports->returningCustomerRate(BranchId::fromInt(self::BRANCH)));
    }

    public function testReturningRateIsZeroWithoutCompletedBookings(): void
    {
        $this->seedScheduled('2026-08-01 09:00:00', customerId: 10);

        $this->assertSame(0, $this->reports->returningCustomerRate(BranchId::fromInt(self::BRANCH)));
    }

    public function testReturningRateIsBranchScoped(): void
    {
        // A repeat customer at another branch must not affect this branch's rate.
        $this->seedCompleted('2026-08-01 09:00:00', customerId: 10, branchId: self::OTHER_BRANCH);
        $this->seedCompleted('2026-08-02 09:00:00', customerId: 10, branchId: self::OTHER_BRANCH);
        $this->seedCompleted('2026-08-03 09:00:00', customerId: 11, branchId: self::BRANCH);

        // This branch has one customer with a single completed booking → 0% returning.
        $this->assertSame(0, $this->reports->returningCustomerRate(BranchId::fromInt(self::BRANCH)));
    }

    // ---------------------------------------------------------------------
    // Seeding helpers — bookings written through the real repository
    // ---------------------------------------------------------------------

    /**
     * @param list<BookingLine>|null $lines
     */
    private function seedCompleted(
        string $startUtc,
        ?array $lines = null,
        int $customerId = 10,
        int $branchId = self::BRANCH,
    ): void {
        $booking = $this->schedule($startUtc, $lines, $customerId, $branchId);
        $booking->start();
        $booking->complete();
        $this->bookings->save($booking);
    }

    /**
     * @param list<BookingLine>|null $lines
     */
    private function seedCancelled(
        string $startUtc,
        ?array $lines = null,
        int $customerId = 10,
        int $branchId = self::BRANCH,
    ): void {
        $booking = $this->schedule($startUtc, $lines, $customerId, $branchId);
        $booking->cancel();
        $this->bookings->save($booking);
    }

    /**
     * @param list<BookingLine>|null $lines
     */
    private function seedNoShow(
        string $startUtc,
        ?array $lines = null,
        int $customerId = 10,
        int $branchId = self::BRANCH,
    ): void {
        $booking = $this->schedule($startUtc, $lines, $customerId, $branchId);
        $booking->markNoShow();
        $this->bookings->save($booking);
    }

    /**
     * @param list<BookingLine>|null $lines
     */
    private function seedScheduled(
        string $startUtc,
        ?array $lines = null,
        int $customerId = 10,
        int $branchId = self::BRANCH,
    ): void {
        $this->bookings->save($this->schedule($startUtc, $lines, $customerId, $branchId));
    }

    /**
     * @param list<BookingLine>|null $lines
     */
    private function schedule(string $startUtc, ?array $lines, int $customerId, int $branchId): Booking
    {
        return Booking::schedule(
            branchId: BranchId::fromInt($branchId),
            customerId: CustomerId::fromInt($customerId),
            vehicleId: VehicleId::fromInt(20),
            reference: BookingReference::fromString(sprintf('BK-%06d', $this->nextReference++)),
            start: $this->utc($startUtc),
            lines: $lines ?? [$this->line()],
        );
    }

    private function line(
        int $serviceId = 1,
        string $name = 'Exterior Wash',
        int $minorUnits = 5000,
        int $quantity = 1,
        string $currency = 'SAR',
    ): BookingLine {
        return BookingLine::create(
            serviceId: $serviceId,
            name: $name,
            unitPrice: Money::fromMinorUnits($minorUnits, Currency::fromCode($currency)),
            durationMinutes: 30,
            quantity: $quantity,
        );
    }

    private function augustUtc(): DateRange
    {
        return DateRange::between($this->utc('2026-08-01 00:00:00'), $this->utc('2026-09-01 00:00:00'));
    }

    private function utc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private function sar(): Currency
    {
        return Currency::fromCode('SAR');
    }
}
