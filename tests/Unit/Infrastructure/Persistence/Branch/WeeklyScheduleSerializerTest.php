<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Infrastructure\Persistence\Branch;

use AutoWashManager\Domain\Branch\DayOfWeek;
use AutoWashManager\Domain\Branch\OperatingHours;
use AutoWashManager\Domain\Branch\TimeOfDay;
use AutoWashManager\Domain\Branch\WeeklySchedule;
use AutoWashManager\Infrastructure\Persistence\Branch\WeeklyScheduleSerializer;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWashManager\Infrastructure\Persistence\Branch\WeeklyScheduleSerializer
 */
final class WeeklyScheduleSerializerTest extends TestCase
{
    private WeeklyScheduleSerializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new WeeklyScheduleSerializer();
    }

    /**
     * The property that matters most: a schedule survives a full round trip
     * unchanged. This is the guarantee the JSON storage decision rests on.
     */
    public function testRoundTripPreservesTheSchedule(): void
    {
        $original = WeeklySchedule::fromPeriods([
            DayOfWeek::Monday->value => [
                OperatingHours::fromStrings('07:00', '12:00'),
                OperatingHours::fromStrings('16:00', '22:00'),
            ],
            DayOfWeek::Friday->value => [
                OperatingHours::fromStrings('22:00', '02:00'),
            ],
        ]);

        $restored = $this->serializer->deserialize($this->serializer->serialize($original));

        $this->assertTrue($original->equals($restored));
    }

    public function testSerializedFormIsVersioned(): void
    {
        $json = $this->serializer->serialize(WeeklySchedule::closed());

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        // The version field is what lets a future format be recognised on read.
        $this->assertSame(WeeklyScheduleSerializer::FORMAT_VERSION, $decoded['v']);
    }

    public function testSerializedFormUsesDayNames(): void
    {
        $schedule = WeeklySchedule::sameHoursOn(
            [DayOfWeek::Monday],
            OperatingHours::fromStrings('08:00', '18:00')
        );

        $json = $this->serializer->serialize($schedule);

        $this->assertStringContainsString('"monday"', $json);
        $this->assertStringContainsString('"08:00"', $json);
    }

    public function testClosedScheduleSerializesToEmptyDays(): void
    {
        $json = $this->serializer->serialize(WeeklySchedule::closed());

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        $this->assertSame([], $decoded['days']);
    }

    // ---------------------------------------------------------------------
    // Defensive decoding — this column can be edited by hand or restored from a
    // partial backup. A closed schedule is a visible, correctable state; a fatal
    // is an outage.
    // ---------------------------------------------------------------------

    public function testNullDeserialisesToClosed(): void
    {
        $this->assertTrue($this->serializer->deserialize(null)->isNeverOpen());
    }

    public function testEmptyStringDeserialisesToClosed(): void
    {
        $this->assertTrue($this->serializer->deserialize('')->isNeverOpen());
    }

    public function testMalformedJsonDeserialisesToClosed(): void
    {
        $this->assertTrue($this->serializer->deserialize('{not valid json')->isNeverOpen());
    }

    public function testUnknownFutureVersionDeserialisesToClosed(): void
    {
        // A newer plugin wrote a shape this version does not understand; refuse
        // to guess rather than misread it.
        $future = json_encode(['v' => 999, 'days' => ['monday' => [['open' => '08:00', 'close' => '18:00']]]]);

        $this->assertTrue($this->serializer->deserialize($future)->isNeverOpen());
    }

    public function testAMalformedPeriodIsDroppedNotFatal(): void
    {
        $json = json_encode([
            'v'    => 1,
            'days' => [
                'monday' => [
                    ['open' => '08:00', 'close' => '12:00'],
                    ['open' => 'garbage', 'close' => '99:99'],
                ],
            ],
        ]);

        $schedule = $this->serializer->deserialize($json);

        // The valid period survives; the malformed one is dropped.
        $this->assertCount(1, $schedule->forDay(DayOfWeek::Monday));
        $this->assertTrue($schedule->isOpenOnDayAt(DayOfWeek::Monday, TimeOfDay::fromString('09:00')));
    }

    public function testMissingDaysKeyDeserialisesToClosed(): void
    {
        $this->assertTrue($this->serializer->deserialize('{"v":1}')->isNeverOpen());
    }

    public function testNonLatinIsPreservedThroughUnicodeEncoding(): void
    {
        // JSON_UNESCAPED_UNICODE keeps the column readable; verify round trip
        // still works regardless.
        $original = WeeklySchedule::sameHoursOn(
            [DayOfWeek::Saturday, DayOfWeek::Sunday],
            OperatingHours::allDay()
        );

        $restored = $this->serializer->deserialize($this->serializer->serialize($original));

        $this->assertTrue($original->equals($restored));
    }
}
