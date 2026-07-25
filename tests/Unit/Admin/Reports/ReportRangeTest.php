<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Admin\Reports;

use AutoWashManager\Admin\Reports\ReportRange;
use AutoWashManager\Domain\Shared\Timezone;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * The reports date-range resolver, tested with WordPress unloaded.
 *
 * Same split as the FormInput classes: the screen sanitises $_GET, this class does
 * the date arithmetic, and that arithmetic is the correctness-sensitive part — it
 * is the reports screen's single timezone boundary, so a bug here shows the wrong
 * days. Every case is asserted in a non-UTC branch (Asia/Riyadh, UTC+3), because a
 * UTC branch would hide exactly the boundary bugs worth catching.
 *
 * @covers \AutoWashManager\Admin\Reports\ReportRange
 */
final class ReportRangeTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Today
    // ---------------------------------------------------------------------

    public function testTodayIsTheBranchsLocalDayAsUtcBounds(): void
    {
        // 08:00 UTC on 1 Aug is 11:00 Riyadh. The local day 1 Aug is
        // 31 Jul 21:00 UTC to 1 Aug 21:00 UTC.
        $range = ReportRange::fromRequest(
            $this->riyadh(),
            ReportRange::TODAY,
            null,
            null,
            $this->at('2026-08-01 08:00:00')
        );

        $this->assertSame(ReportRange::TODAY, $range->preset);
        $this->assertSame('2026-07-31 21:00:00', $range->range->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-01 21:00:00', $range->range->end->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-01', $range->fromLabel);
        $this->assertSame('2026-08-01', $range->toLabel);
    }

    public function testTodayIsChosenInBranchTimeNotUtcTime(): void
    {
        // 22:00 UTC on 1 Aug is 01:00 Riyadh on 2 Aug — locally the day is 2 Aug.
        $range = ReportRange::fromRequest(
            $this->riyadh(),
            ReportRange::TODAY,
            null,
            null,
            $this->at('2026-08-01 22:00:00')
        );

        $this->assertSame('2026-08-02', $range->fromLabel);
        $this->assertSame('2026-08-01 21:00:00', $range->range->start->format('Y-m-d H:i:s'));
    }

    // ---------------------------------------------------------------------
    // Week
    // ---------------------------------------------------------------------

    public function testThisWeekIsMondayToSundayLocal(): void
    {
        // 1 Aug 2026 is a Saturday; its Monday is 27 Jul, Sunday 2 Aug.
        $range = ReportRange::fromRequest(
            $this->riyadh(),
            ReportRange::WEEK,
            null,
            null,
            $this->at('2026-08-01 08:00:00')
        );

        $this->assertSame(ReportRange::WEEK, $range->preset);
        $this->assertSame('2026-07-27', $range->fromLabel);
        $this->assertSame('2026-08-02', $range->toLabel);
        // Monday 27 Jul 00:00 Riyadh is 26 Jul 21:00 UTC; the end is the Monday
        // after Sunday, i.e. 3 Aug 00:00 Riyadh = 2 Aug 21:00 UTC.
        $this->assertSame('2026-07-26 21:00:00', $range->range->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-02 21:00:00', $range->range->end->format('Y-m-d H:i:s'));
    }

    // ---------------------------------------------------------------------
    // Month
    // ---------------------------------------------------------------------

    public function testThisMonthIsTheLocalCalendarMonth(): void
    {
        $range = ReportRange::fromRequest(
            $this->riyadh(),
            ReportRange::MONTH,
            null,
            null,
            $this->at('2026-08-15 08:00:00')
        );

        $this->assertSame(ReportRange::MONTH, $range->preset);
        $this->assertSame('2026-08-01', $range->fromLabel);
        $this->assertSame('2026-08-31', $range->toLabel);
        $this->assertSame('2026-07-31 21:00:00', $range->range->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-31 21:00:00', $range->range->end->format('Y-m-d H:i:s'));
    }

    public function testAnUnknownPresetFallsBackToTheMonth(): void
    {
        $range = ReportRange::fromRequest($this->riyadh(), 'nonsense', null, null, $this->at('2026-08-15 08:00:00'));

        $this->assertSame(ReportRange::MONTH, $range->preset);
        $this->assertSame('2026-08-01', $range->fromLabel);
    }

    // ---------------------------------------------------------------------
    // Custom
    // ---------------------------------------------------------------------

    public function testACustomRangeSpansTheInclusiveLocalDays(): void
    {
        $range = ReportRange::fromRequest(
            $this->riyadh(),
            ReportRange::CUSTOM,
            '2026-08-01',
            '2026-08-03',
            $this->at('2026-08-15 08:00:00')
        );

        $this->assertSame(ReportRange::CUSTOM, $range->preset);
        $this->assertSame('2026-08-01', $range->fromLabel);
        $this->assertSame('2026-08-03', $range->toLabel);
        // 1 Aug 00:00 Riyadh → 4 Aug 00:00 Riyadh (exclusive), i.e. the whole of
        // the 3rd is included.
        $this->assertSame('2026-07-31 21:00:00', $range->range->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-03 21:00:00', $range->range->end->format('Y-m-d H:i:s'));
    }

    public function testASingleDayCustomRangeIsThatWholeDay(): void
    {
        $range = ReportRange::fromRequest(
            $this->riyadh(),
            ReportRange::CUSTOM,
            '2026-08-01',
            '2026-08-01',
            $this->at('2026-08-15 08:00:00')
        );

        $this->assertSame('2026-07-31 21:00:00', $range->range->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-01 21:00:00', $range->range->end->format('Y-m-d H:i:s'));
    }

    public function testAReversedCustomPairIsPutBackInOrder(): void
    {
        $range = ReportRange::fromRequest(
            $this->riyadh(),
            ReportRange::CUSTOM,
            '2026-08-10',
            '2026-08-01',
            $this->at('2026-08-15 08:00:00')
        );

        $this->assertSame('2026-08-01', $range->fromLabel);
        $this->assertSame('2026-08-10', $range->toLabel);
    }

    public function testACustomRangeWithAMissingDateFallsBackToTheMonth(): void
    {
        $range = ReportRange::fromRequest(
            $this->riyadh(),
            ReportRange::CUSTOM,
            '2026-08-01',
            null,
            $this->at('2026-08-15 08:00:00')
        );

        $this->assertSame(ReportRange::MONTH, $range->preset);
    }

    public function testACustomRangeWithAMalformedDateFallsBackToTheMonth(): void
    {
        foreach (['01-08-2026', '2026/08/01', 'today', '2026-13-01'] as $bad) {
            $range = ReportRange::fromRequest(
                $this->riyadh(),
                ReportRange::CUSTOM,
                $bad,
                '2026-08-10',
                $this->at('2026-08-15 08:00:00')
            );

            $this->assertSame(ReportRange::MONTH, $range->preset, sprintf('"%s" should fall back.', $bad));
        }
    }

    public function testAnImpossibleDayIsRejectedRatherThanRolledOver(): void
    {
        // PHP would roll 30 Feb into March; a custom range with it must not.
        $range = ReportRange::fromRequest(
            $this->riyadh(),
            ReportRange::CUSTOM,
            '2026-02-30',
            '2026-03-05',
            $this->at('2026-08-15 08:00:00')
        );

        $this->assertSame(ReportRange::MONTH, $range->preset);
    }

    // ---------------------------------------------------------------------
    // Timezone independence
    // ---------------------------------------------------------------------

    public function testAUtcBranchNeedsNoShift(): void
    {
        $range = ReportRange::fromRequest(
            Timezone::utc(),
            ReportRange::TODAY,
            null,
            null,
            $this->at('2026-08-01 08:00:00')
        );

        $this->assertSame('2026-08-01 00:00:00', $range->range->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-02 00:00:00', $range->range->end->format('Y-m-d H:i:s'));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function riyadh(): Timezone
    {
        return Timezone::fromString('Asia/Riyadh');
    }

    private function at(string $utc): DateTimeImmutable
    {
        return new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    }
}
