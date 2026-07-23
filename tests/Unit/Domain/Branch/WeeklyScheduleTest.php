<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Branch;

use AutoWashManager\Domain\Branch\DayOfWeek;
use AutoWashManager\Domain\Branch\OperatingHours;
use AutoWashManager\Domain\Branch\TimeOfDay;
use AutoWashManager\Domain\Branch\WeeklySchedule;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Timezone;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWashManager\Domain\Branch\WeeklySchedule
 * @covers \AutoWashManager\Domain\Branch\OperatingHours
 * @covers \AutoWashManager\Domain\Branch\DayOfWeek
 */
final class WeeklyScheduleTest extends TestCase
{
    public function testClosedScheduleIsNeverOpen(): void
    {
        $schedule = WeeklySchedule::closed();

        $this->assertTrue($schedule->isNeverOpen());
        $this->assertTrue($schedule->isClosedOn(DayOfWeek::Monday));
    }

    public function testSimpleDayIsOpenDuringItsHours(): void
    {
        $schedule = WeeklySchedule::sameHoursOn(
            [DayOfWeek::Monday],
            OperatingHours::fromStrings('08:00', '18:00')
        );

        $this->assertTrue($schedule->isOpenOnDayAt(DayOfWeek::Monday, TimeOfDay::fromString('09:00')));
        $this->assertFalse($schedule->isOpenOnDayAt(DayOfWeek::Monday, TimeOfDay::fromString('07:59')));
        $this->assertTrue($schedule->isClosedOn(DayOfWeek::Tuesday));
    }

    /**
     * Half-open: a period ending at 12:00 does not cover 12:00.
     */
    public function testClosingMinuteIsExcluded(): void
    {
        $schedule = WeeklySchedule::sameHoursOn(
            [DayOfWeek::Monday],
            OperatingHours::fromStrings('08:00', '12:00')
        );

        $this->assertTrue($schedule->isOpenOnDayAt(DayOfWeek::Monday, TimeOfDay::fromString('11:59')));
        $this->assertFalse($schedule->isOpenOnDayAt(DayOfWeek::Monday, TimeOfDay::fromString('12:00')));
    }

    // ---------------------------------------------------------------------
    // Split shifts — the feature the JSON storage decision was made to support.
    // ---------------------------------------------------------------------

    public function testSplitShiftIsClosedDuringTheBreak(): void
    {
        $schedule = WeeklySchedule::fromPeriods([
            DayOfWeek::Monday->value => [
                OperatingHours::fromStrings('07:00', '12:00'),
                OperatingHours::fromStrings('16:00', '22:00'),
            ],
        ]);

        $this->assertTrue($schedule->isOpenOnDayAt(DayOfWeek::Monday, TimeOfDay::fromString('09:00')));
        $this->assertFalse($schedule->isOpenOnDayAt(DayOfWeek::Monday, TimeOfDay::fromString('14:00')));
        $this->assertTrue($schedule->isOpenOnDayAt(DayOfWeek::Monday, TimeOfDay::fromString('18:00')));
    }

    public function testOverlappingPeriodsAreRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessageMatches('/overlap/');

        WeeklySchedule::fromPeriods([
            DayOfWeek::Monday->value => [
                OperatingHours::fromStrings('08:00', '13:00'),
                OperatingHours::fromStrings('12:00', '18:00'),
            ],
        ]);
    }

    // ---------------------------------------------------------------------
    // Overnight shifts
    // ---------------------------------------------------------------------

    public function testOvernightShiftCoversAfterMidnight(): void
    {
        // Friday 22:00 -> Saturday 02:00.
        $schedule = WeeklySchedule::sameHoursOn(
            [DayOfWeek::Friday],
            OperatingHours::fromStrings('22:00', '02:00')
        );

        // Friday 23:00 is inside Friday's own entry.
        $this->assertTrue($schedule->isOpenOnDayAt(DayOfWeek::Friday, TimeOfDay::fromString('23:00')));

        // Saturday 01:00 is covered by Friday's spill-over, not a Saturday entry.
        $this->assertTrue($schedule->isOpenOnDayAt(DayOfWeek::Saturday, TimeOfDay::fromString('01:00')));

        // Saturday 03:00 is after the overnight period ends.
        $this->assertFalse($schedule->isOpenOnDayAt(DayOfWeek::Saturday, TimeOfDay::fromString('03:00')));
    }

    public function testAllDayScheduleIsAlwaysOpen(): void
    {
        $schedule = WeeklySchedule::sameHoursOn([DayOfWeek::Monday], OperatingHours::allDay());

        $this->assertTrue($schedule->isOpenOnDayAt(DayOfWeek::Monday, TimeOfDay::fromString('00:00')));
        $this->assertTrue($schedule->isOpenOnDayAt(DayOfWeek::Monday, TimeOfDay::fromString('23:59')));
    }

    // ---------------------------------------------------------------------
    // Timezone-aware evaluation — the point of storing IANA identifiers.
    // ---------------------------------------------------------------------

    public function testIsOpenAtConvertsUtcToBranchLocalTime(): void
    {
        // Open Mondays 08:00–18:00 Riyadh time (UTC+3).
        $schedule = WeeklySchedule::sameHoursOn(
            [DayOfWeek::Monday],
            OperatingHours::fromStrings('08:00', '18:00')
        );
        $riyadh = Timezone::fromString('Asia/Riyadh');

        // 06:00 UTC Monday = 09:00 Monday in Riyadh -> open.
        $open = new DateTimeImmutable('2026-08-03 06:00', new DateTimeZone('UTC'));
        $this->assertTrue($schedule->isOpenAt($open, $riyadh));

        // 04:00 UTC Monday = 07:00 Monday in Riyadh -> closed.
        $closed = new DateTimeImmutable('2026-08-03 04:00', new DateTimeZone('UTC'));
        $this->assertFalse($schedule->isOpenAt($closed, $riyadh));
    }

    /**
     * A UTC instant near midnight falls on a different weekday depending on the
     * zone; the schedule must honour the branch's local day.
     */
    public function testLocalDayBoundaryIsRespected(): void
    {
        // Open only on Monday.
        $schedule = WeeklySchedule::sameHoursOn(
            [DayOfWeek::Monday],
            OperatingHours::allDay()
        );
        $riyadh = Timezone::fromString('Asia/Riyadh');

        // Sunday 22:00 UTC = Monday 01:00 Riyadh -> open (local Monday).
        $instant = new DateTimeImmutable('2026-08-02 22:00', new DateTimeZone('UTC'));
        $this->assertTrue($schedule->isOpenAt($instant, $riyadh));
    }

    public function testWeeklyOpenMinutesSumsAllPeriods(): void
    {
        $schedule = WeeklySchedule::fromPeriods([
            DayOfWeek::Monday->value => [
                OperatingHours::fromStrings('08:00', '12:00'), // 240
                OperatingHours::fromStrings('13:00', '17:00'), // 240
            ],
            DayOfWeek::Tuesday->value => [
                OperatingHours::fromStrings('09:00', '17:00'), // 480
            ],
        ]);

        $this->assertSame(960, $schedule->weeklyOpenMinutes());
    }

    public function testWithDayAddsAndRemoves(): void
    {
        $schedule = WeeklySchedule::closed()
            ->withDay(DayOfWeek::Monday, [OperatingHours::fromStrings('08:00', '18:00')]);

        $this->assertFalse($schedule->isClosedOn(DayOfWeek::Monday));

        $reclosed = $schedule->withDay(DayOfWeek::Monday, []);
        $this->assertTrue($reclosed->isClosedOn(DayOfWeek::Monday));
    }

    public function testPeriodsAreOrderedByOpeningTime(): void
    {
        // Provided out of order; forDay must return them sorted.
        $schedule = WeeklySchedule::fromPeriods([
            DayOfWeek::Monday->value => [
                OperatingHours::fromStrings('16:00', '22:00'),
                OperatingHours::fromStrings('07:00', '12:00'),
            ],
        ]);

        $periods = $schedule->forDay(DayOfWeek::Monday);

        $this->assertSame('07:00', $periods[0]->opensAt->toString());
        $this->assertSame('16:00', $periods[1]->opensAt->toString());
    }

    public function testEquality(): void
    {
        $a = WeeklySchedule::sameHoursOn([DayOfWeek::Monday], OperatingHours::fromStrings('08:00', '18:00'));
        $b = WeeklySchedule::sameHoursOn([DayOfWeek::Monday], OperatingHours::fromStrings('08:00', '18:00'));
        $c = WeeklySchedule::sameHoursOn([DayOfWeek::Tuesday], OperatingHours::fromStrings('08:00', '18:00'));

        $this->assertTrue($a->equals($b));
        $this->assertFalse($a->equals($c));
    }

    public function testZeroLengthOperatingPeriodIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        OperatingHours::fromStrings('08:00', '08:00');
    }

    public function testDayOfWeekDerivesFromDate(): void
    {
        // 2026-08-03 is a Monday.
        $monday = new DateTimeImmutable('2026-08-03', new DateTimeZone('UTC'));

        $this->assertSame(DayOfWeek::Monday, DayOfWeek::fromDate($monday));
    }

    public function testDayOfWeekPreviousWraps(): void
    {
        $this->assertSame(DayOfWeek::Sunday, DayOfWeek::Monday->previous());
        $this->assertSame(DayOfWeek::Monday, DayOfWeek::Sunday->next());
    }
}
