<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Shared;

use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Timezone;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWashManager\Domain\Shared\Timezone
 */
final class TimezoneTest extends TestCase
{
    public function testAcceptsValidIanaIdentifier(): void
    {
        $tz = Timezone::fromString('Asia/Riyadh');

        $this->assertSame('Asia/Riyadh', $tz->identifier);
        $this->assertSame('Asia/Riyadh', $tz->toDateTimeZone()->getName());
    }

    public function testUtcFactory(): void
    {
        $this->assertSame('UTC', Timezone::utc()->identifier);
    }

    /**
     * Fixed offsets are the whole reason this class exists: they cannot express
     * daylight saving, so a branch stored with one drifts twice a year.
     *
     * @dataProvider offsetProvider
     */
    public function testFixedOffsetsAreRejectedWithAClearReason(string $offset): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessageMatches('/offset|IANA/');

        Timezone::fromString($offset);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function offsetProvider(): iterable
    {
        yield 'plus offset'       => ['+03:00'];
        yield 'minus offset'      => ['-05:00'];
        yield 'short offset'      => ['+3'];
        yield 'gmt offset'        => ['GMT+3'];
        yield 'utc offset'        => ['UTC+2'];
    }

    /**
     * @dataProvider invalidProvider
     */
    public function testInvalidIdentifiersAreRejected(string $input): void
    {
        $this->expectException(InvalidValueException::class);

        Timezone::fromString($input);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'empty'      => [''];
        yield 'nonsense'   => ['Not/AZone'];
        yield 'misspelled' => ['Asia/Riyad'];
    }

    public function testEquality(): void
    {
        $this->assertTrue(Timezone::fromString('Europe/London')->equals(Timezone::fromString('Europe/London')));
        $this->assertFalse(Timezone::fromString('Europe/London')->equals(Timezone::fromString('Europe/Paris')));
    }
}
