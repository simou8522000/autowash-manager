<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Branch;

use AutoWashManager\Domain\Branch\TimeOfDay;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWashManager\Domain\Branch\TimeOfDay
 */
final class TimeOfDayTest extends TestCase
{
    public function testParsesHoursAndMinutes(): void
    {
        $time = TimeOfDay::fromString('08:30');

        $this->assertSame(8, $time->hours());
        $this->assertSame(30, $time->minutesPastHour());
        $this->assertSame(510, $time->minutes);
        $this->assertSame('08:30', $time->toString());
    }

    public function testEndOfDayBoundaryIsAccepted(): void
    {
        // 24:00 exists so a 24-hour branch is 00:00–24:00 with no special case.
        $end = TimeOfDay::fromString('24:00');

        $this->assertSame(TimeOfDay::MINUTES_PER_DAY, $end->minutes);
        $this->assertSame('24:00', $end->toString());
    }

    public function testMidnightAndEndOfDayFactories(): void
    {
        $this->assertSame(0, TimeOfDay::midnight()->minutes);
        $this->assertSame(1440, TimeOfDay::endOfDay()->minutes);
    }

    public function testComparisons(): void
    {
        $morning = TimeOfDay::fromString('08:00');
        $evening = TimeOfDay::fromString('20:00');

        $this->assertTrue($morning->isBefore($evening));
        $this->assertTrue($evening->isAfter($morning));
        $this->assertTrue($morning->isAtOrAfter(TimeOfDay::fromString('08:00')));
        $this->assertFalse($morning->isAfter(TimeOfDay::fromString('08:00')));
    }

    /**
     * @dataProvider invalidTimeProvider
     */
    public function testInvalidTimesAreRejected(string $input): void
    {
        $this->expectException(InvalidValueException::class);

        TimeOfDay::fromString($input);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTimeProvider(): iterable
    {
        yield 'past end of day' => ['24:01'];
        yield 'invalid minutes' => ['08:60'];
        yield 'not a time'      => ['morning'];
        yield 'empty'           => [''];
        yield 'no minutes'      => ['08'];
    }

    public function testMinutesBeyondDayAreRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        TimeOfDay::fromMinutes(1441);
    }

    public function testNegativeMinutesAreRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        TimeOfDay::fromMinutes(-1);
    }
}
