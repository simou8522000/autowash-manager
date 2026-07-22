<?php

declare(strict_types=1);

namespace AutoWash\Manager\Tests\Unit\Domain\Shared;

use AutoWash\Manager\Domain\Branch\BranchId;
use AutoWash\Manager\Domain\Customer\CustomerId;
use AutoWash\Manager\Domain\Shared\DateRange;
use AutoWash\Manager\Domain\Shared\EmailAddress;
use AutoWash\Manager\Domain\Shared\Exception\InvalidValueException;
use AutoWash\Manager\Domain\Vehicle\PlateNumber;
use AutoWash\Manager\Domain\Vehicle\VehicleId;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWash\Manager\Domain\Shared\AbstractId
 * @covers \AutoWash\Manager\Domain\Shared\EmailAddress
 * @covers \AutoWash\Manager\Domain\Shared\DateRange
 * @covers \AutoWash\Manager\Domain\Vehicle\PlateNumber
 */
final class ValueObjectTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Typed identifiers
    // ---------------------------------------------------------------------

    /**
     * The reason typed IDs exist: a CustomerId and a VehicleId holding the same
     * number are not the same thing and must never compare equal.
     */
    public function testIdentifiersOfDifferentTypesNeverCompareEqual(): void
    {
        $this->assertFalse(CustomerId::fromInt(7)->equals(VehicleId::fromInt(7)));
        $this->assertTrue(CustomerId::fromInt(7)->equals(CustomerId::fromInt(7)));
    }

    public function testIdentifiersParseDatabaseStrings(): void
    {
        // wpdb returns every column as a string.
        $this->assertSame(42, BranchId::fromScalar('42')->toInt());
        $this->assertSame(42, BranchId::fromScalar(42)->toInt());
    }

    public function testNullableIdentifierReturnsNullForAbsentValue(): void
    {
        $this->assertNull(BranchId::fromNullable(null));
        $this->assertNull(BranchId::fromNullable(''));
        $this->assertSame(3, BranchId::fromNullable('3')?->toInt());
    }

    /**
     * Zero is rejected rather than treated as "unsaved". An unpersisted entity
     * holds null, which is unambiguous.
     *
     * @dataProvider invalidIdProvider
     */
    public function testInvalidIdentifiersAreRejected(int $value): void
    {
        $this->expectException(InvalidValueException::class);

        CustomerId::fromInt($value);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidIdProvider(): iterable
    {
        yield 'zero'     => [0];
        yield 'negative' => [-1];
    }

    public function testIdentifierErrorMessageNamesTheType(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessageMatches('/Customer ID/');

        CustomerId::fromInt(0);
    }

    public function testNonNumericStringIdentifierIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        BranchId::fromScalar('abc');
    }

    // ---------------------------------------------------------------------
    // EmailAddress
    // ---------------------------------------------------------------------

    public function testEmailDomainIsLowercasedButLocalPartIsPreserved(): void
    {
        $email = EmailAddress::fromString('John.Doe@EXAMPLE.COM');

        $this->assertSame('John.Doe@example.com', $email->value);
        $this->assertSame('example.com', $email->domain());
    }

    public function testNullableEmailAllowsWalkInCustomersWithoutOne(): void
    {
        $this->assertNull(EmailAddress::fromNullable(null));
        $this->assertNull(EmailAddress::fromNullable('   '));
        $this->assertNotNull(EmailAddress::fromNullable('a@b.com'));
    }

    /**
     * @dataProvider invalidEmailProvider
     */
    public function testInvalidEmailsAreRejected(string $email): void
    {
        $this->expectException(InvalidValueException::class);

        EmailAddress::fromString($email);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidEmailProvider(): iterable
    {
        yield 'empty'      => [''];
        yield 'no at'      => ['not-an-email'];
        yield 'no domain'  => ['user@'];
        yield 'no local'   => ['@example.com'];
        yield 'spaces'     => ['user name@example.com'];
        yield 'too long'   => [str_repeat('a', 250) . '@example.com'];
    }

    // ---------------------------------------------------------------------
    // PlateNumber
    // ---------------------------------------------------------------------

    /**
     * The same car typed three ways at the counter must resolve to one vehicle,
     * or the service history splits.
     *
     * @dataProvider equivalentPlateProvider
     */
    public function testPlatesNormaliseForComparison(string $input): void
    {
        $this->assertSame('ABC1234', PlateNumber::fromString($input)->comparable());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function equivalentPlateProvider(): iterable
    {
        yield 'spaced'     => ['ABC 1234'];
        yield 'hyphenated' => ['ABC-1234'];
        yield 'lowercase'  => ['abc1234'];
        yield 'mixed case' => ['Abc 1234'];
        yield 'tight'      => ['ABC1234'];
        yield 'padded'     => ['  ABC 1234  '];
    }

    public function testPlateKeepsTheOperatorsFormattingForDisplay(): void
    {
        $plate = PlateNumber::fromString('abc-1234');

        $this->assertSame('abc-1234', $plate->display());
        $this->assertSame('ABC1234', $plate->comparable());
    }

    public function testPlateEqualityIgnoresFormatting(): void
    {
        $this->assertTrue(
            PlateNumber::fromString('ABC 1234')->equals(PlateNumber::fromString('abc-1234'))
        );
    }

    public function testNonLatinPlatesAreAccepted(): void
    {
        // Rejecting a valid plate blocks a real booking at the counter.
        $plate = PlateNumber::fromString('أ ب ج ١٢٣');

        $this->assertNotSame('', $plate->comparable());
    }

    /**
     * @dataProvider invalidPlateProvider
     */
    public function testInvalidPlatesAreRejected(string $input): void
    {
        $this->expectException(InvalidValueException::class);

        PlateNumber::fromString($input);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPlateProvider(): iterable
    {
        yield 'empty'            => [''];
        yield 'whitespace only'  => ['   '];
        yield 'punctuation only' => ['---'];
        yield 'too long'         => [str_repeat('A', 21)];
        yield 'html injection'   => ['<script>x</script>'];
        yield 'quote'            => ["ABC'1234"];
    }

    // ---------------------------------------------------------------------
    // DateRange — half-open interval semantics
    // ---------------------------------------------------------------------

    /**
     * The critical scheduling property. A bay booked 09:00-10:00 and another
     * booked 10:00-11:00 must NOT be considered overlapping, or the
     * availability checker reports "full" when the day is half empty.
     */
    public function testAdjacentRangesDoNotOverlap(): void
    {
        $morning = DateRange::between($this->utc('09:00'), $this->utc('10:00'));
        $later   = DateRange::between($this->utc('10:00'), $this->utc('11:00'));

        $this->assertFalse($morning->overlaps($later));
        $this->assertFalse($later->overlaps($morning));
    }

    public function testGenuinelyOverlappingRangesAreDetected(): void
    {
        $a = DateRange::between($this->utc('09:00'), $this->utc('10:30'));
        $b = DateRange::between($this->utc('10:00'), $this->utc('11:00'));

        $this->assertTrue($a->overlaps($b));
        $this->assertTrue($b->overlaps($a));
    }

    public function testContainedRangeOverlaps(): void
    {
        $outer = DateRange::between($this->utc('09:00'), $this->utc('12:00'));
        $inner = DateRange::between($this->utc('10:00'), $this->utc('11:00'));

        $this->assertTrue($outer->overlaps($inner));
        $this->assertTrue($inner->isWithin($outer));
        $this->assertFalse($outer->isWithin($inner));
    }

    public function testContainsExcludesTheEndInstant(): void
    {
        $range = DateRange::between($this->utc('09:00'), $this->utc('10:00'));

        $this->assertTrue($range->contains($this->utc('09:00')));
        $this->assertTrue($range->contains($this->utc('09:59')));
        $this->assertFalse($range->contains($this->utc('10:00')));
    }

    public function testFromDurationBuildsTheExpectedRange(): void
    {
        $range = DateRange::fromDuration($this->utc('09:00'), 45);

        $this->assertSame(45, $range->durationInMinutes());
        $this->assertSame('09:45', $range->end->format('H:i'));
    }

    public function testNonUtcInputIsConvertedRatherThanCompared(): void
    {
        $riyadh = new DateTimeImmutable('2026-08-01 12:00', new DateTimeZone('Asia/Riyadh'));
        $range  = DateRange::fromDuration($riyadh, 60);

        $this->assertSame('UTC', $range->start->getTimezone()->getName());
        $this->assertSame('09:00', $range->start->format('H:i'));
    }

    public function testEndMustBeAfterStart(): void
    {
        $this->expectException(InvalidValueException::class);

        DateRange::between($this->utc('10:00'), $this->utc('09:00'));
    }

    public function testZeroLengthRangeIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        DateRange::between($this->utc('10:00'), $this->utc('10:00'));
    }

    public function testZeroDurationIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        DateRange::fromDuration($this->utc('09:00'), 0);
    }

    private function utc(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-08-01 ' . $time, new DateTimeZone('UTC'));
    }
}
