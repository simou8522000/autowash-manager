<?php

declare(strict_types=1);

namespace AutoWash\Manager\Tests\Unit\Domain\Shared;

use AutoWash\Manager\Domain\Shared\Currency;
use AutoWash\Manager\Domain\Shared\Exception\InvalidValueException;
use AutoWash\Manager\Domain\Shared\Money;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWash\Manager\Domain\Shared\Money
 * @covers \AutoWash\Manager\Domain\Shared\Currency
 */
final class MoneyTest extends TestCase
{
    private Currency $usd;
    private Currency $jpy;
    private Currency $kwd;

    protected function setUp(): void
    {
        $this->usd = Currency::fromCode('USD');
        $this->jpy = Currency::fromCode('JPY');
        $this->kwd = Currency::fromCode('KWD');
    }

    public function testMinorUnitsAreStoredExactly(): void
    {
        $money = Money::fromMinorUnits(2550, $this->usd);

        $this->assertSame(2550, $money->minorUnits);
        $this->assertSame('25.50', $money->toDecimalString());
    }

    /**
     * The defining test for this class. 0.1 + 0.2 !== 0.3 in binary floating
     * point; in integer minor units it is exact.
     */
    public function testTheClassicFloatingPointErrorDoesNotOccur(): void
    {
        $a = Money::fromDecimalString('0.10', $this->usd);
        $b = Money::fromDecimalString('0.20', $this->usd);

        $this->assertSame('0.30', $a->add($b)->toDecimalString());
        $this->assertTrue($a->add($b)->equals(Money::fromDecimalString('0.30', $this->usd)));
    }

    public function testRepeatedAdditionStaysExact(): void
    {
        $total = Money::zero($this->usd);
        $tenth = Money::fromDecimalString('0.10', $this->usd);

        for ($i = 0; $i < 100; ++$i) {
            $total = $total->add($tenth);
        }

        $this->assertSame('10.00', $total->toDecimalString());
        $this->assertSame(1000, $total->minorUnits);
    }

    // ---------------------------------------------------------------------
    // Currency exponents — the failure here is silent and off by 100x.
    // ---------------------------------------------------------------------

    public function testZeroDecimalCurrencyUsesNoFraction(): void
    {
        $money = Money::fromDecimalString('1000', $this->jpy);

        $this->assertSame(1000, $money->minorUnits);
        $this->assertSame('1000', $money->toDecimalString());
    }

    public function testThreeDecimalCurrencyUsesThousandths(): void
    {
        $money = Money::fromDecimalString('1.500', $this->kwd);

        $this->assertSame(1500, $money->minorUnits);
        $this->assertSame('1.500', $money->toDecimalString());
    }

    public function testTooManyDecimalPlacesIsRejectedRatherThanRounded(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessageMatches('/at most 2 decimal/');

        Money::fromDecimalString('25.505', $this->usd);
    }

    public function testFractionIsPaddedToTheCurrencyExponent(): void
    {
        $this->assertSame(2500, Money::fromDecimalString('25.0', $this->usd)->minorUnits);
        $this->assertSame(2500, Money::fromDecimalString('25', $this->usd)->minorUnits);
    }

    public function testNegativeAmountsParseAndRender(): void
    {
        $money = Money::fromDecimalString('-3.05', $this->usd);

        $this->assertSame(-305, $money->minorUnits);
        $this->assertSame('-3.05', $money->toDecimalString());
        $this->assertTrue($money->isNegative());
    }

    /**
     * @dataProvider malformedAmountProvider
     */
    public function testMalformedAmountsAreRejected(string $input): void
    {
        $this->expectException(InvalidValueException::class);

        Money::fromDecimalString($input, $this->usd);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedAmountProvider(): iterable
    {
        yield 'empty'            => [''];
        yield 'letters'          => ['abc'];
        yield 'comma separator'  => ['1,50'];
        yield 'currency symbol'  => ['$25.50'];
        yield 'two dots'         => ['25.5.0'];
        yield 'trailing dot'     => ['25.'];
        yield 'leading dot'      => ['.50'];
    }

    // ---------------------------------------------------------------------
    // Currency safety
    // ---------------------------------------------------------------------

    public function testAddingDifferentCurrenciesThrows(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessageMatches('/different currencies/');

        Money::fromMinorUnits(100, $this->usd)->add(Money::fromMinorUnits(100, $this->jpy));
    }

    public function testComparingDifferentCurrenciesThrows(): void
    {
        $this->expectException(InvalidValueException::class);

        Money::fromMinorUnits(100, $this->usd)->compareTo(Money::fromMinorUnits(100, $this->jpy));
    }

    public function testEqualsIsFalseAcrossCurrenciesRatherThanThrowing(): void
    {
        // equals() is a predicate, not arithmetic: it must answer, not explode.
        $this->assertFalse(
            Money::fromMinorUnits(100, $this->usd)->equals(Money::fromMinorUnits(100, $this->jpy))
        );
    }

    public function testUnknownButWellFormedCurrencyCodeDefaultsToTwoDecimals(): void
    {
        $this->assertSame(2, Currency::fromCode('xyz')->exponent);
        $this->assertSame('XYZ', Currency::fromCode('xyz')->code);
    }

    /**
     * @dataProvider badCurrencyCodeProvider
     */
    public function testInvalidCurrencyCodesAreRejected(string $code): void
    {
        $this->expectException(InvalidValueException::class);

        Currency::fromCode($code);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badCurrencyCodeProvider(): iterable
    {
        yield 'too short' => ['US'];
        yield 'too long'  => ['USDD'];
        yield 'digits'    => ['US1'];
        yield 'empty'     => [''];
    }

    // ---------------------------------------------------------------------
    // Arithmetic
    // ---------------------------------------------------------------------

    public function testSubtraction(): void
    {
        $result = Money::fromDecimalString('25.50', $this->usd)
            ->subtract(Money::fromDecimalString('5.75', $this->usd));

        $this->assertSame('19.75', $result->toDecimalString());
    }

    public function testMultiplicationRoundsHalfAwayFromZero(): void
    {
        // 2.5 minor units rounds to 3, matching what a printed receipt shows.
        $this->assertSame(3, Money::fromMinorUnits(5, $this->usd)->multiply(0.5)->minorUnits);
        $this->assertSame(-3, Money::fromMinorUnits(-5, $this->usd)->multiply(0.5)->minorUnits);
    }

    public function testMultiplicationByTaxRate(): void
    {
        $net = Money::fromDecimalString('100.00', $this->usd);

        $this->assertSame('15.00', $net->multiply(0.15)->toDecimalString());
    }

    // ---------------------------------------------------------------------
    // Allocation — the money-splitting problem.
    // ---------------------------------------------------------------------

    /**
     * 10.00 split three ways is 3.33 each, totalling 9.99. The missing unit
     * must go somewhere deterministic or the books do not balance.
     */
    public function testAllocationLosesNothing(): void
    {
        $parts = Money::fromDecimalString('10.00', $this->usd)->allocate([1, 1, 1]);

        $this->assertCount(3, $parts);
        $this->assertSame('3.34', $parts[0]->toDecimalString());
        $this->assertSame('3.33', $parts[1]->toDecimalString());
        $this->assertSame('3.33', $parts[2]->toDecimalString());

        $total = $parts[0]->add($parts[1])->add($parts[2]);
        $this->assertSame('10.00', $total->toDecimalString());
    }

    public function testAllocationRespectsUnevenRatios(): void
    {
        $parts = Money::fromDecimalString('100.00', $this->usd)->allocate([70, 30]);

        $this->assertSame('70.00', $parts[0]->toDecimalString());
        $this->assertSame('30.00', $parts[1]->toDecimalString());
    }

    public function testAllocationOfNegativeAmountAlsoLosesNothing(): void
    {
        // A refund split across line items.
        $parts = Money::fromDecimalString('-10.00', $this->usd)->allocate([1, 1, 1]);

        $total = $parts[0]->add($parts[1])->add($parts[2]);
        $this->assertSame('-10.00', $total->toDecimalString());
    }

    public function testAllocationWithZeroRatioGivesNothingToThatShare(): void
    {
        $parts = Money::fromDecimalString('10.00', $this->usd)->allocate([1, 0]);

        $this->assertSame('10.00', $parts[0]->toDecimalString());
        $this->assertSame('0.00', $parts[1]->toDecimalString());
    }

    public function testAllocationRejectsEmptyRatios(): void
    {
        $this->expectException(InvalidValueException::class);

        Money::fromDecimalString('10.00', $this->usd)->allocate([]);
    }

    public function testAllocationRejectsNegativeRatios(): void
    {
        $this->expectException(InvalidValueException::class);

        Money::fromDecimalString('10.00', $this->usd)->allocate([1, -1]);
    }

    public function testAllocationRejectsRatiosSummingToZero(): void
    {
        $this->expectException(InvalidValueException::class);

        Money::fromDecimalString('10.00', $this->usd)->allocate([0, 0]);
    }

    // ---------------------------------------------------------------------
    // Predicates and immutability
    // ---------------------------------------------------------------------

    public function testComparisons(): void
    {
        $small = Money::fromDecimalString('5.00', $this->usd);
        $large = Money::fromDecimalString('10.00', $this->usd);

        $this->assertTrue($large->greaterThan($small));
        $this->assertTrue($small->lessThan($large));
        $this->assertSame(0, $small->compareTo(Money::fromDecimalString('5.00', $this->usd)));
    }

    public function testZeroPredicates(): void
    {
        $zero = Money::zero($this->usd);

        $this->assertTrue($zero->isZero());
        $this->assertFalse($zero->isPositive());
        $this->assertFalse($zero->isNegative());
    }

    public function testOperationsReturnNewInstances(): void
    {
        $original = Money::fromDecimalString('10.00', $this->usd);
        $result   = $original->add(Money::fromDecimalString('5.00', $this->usd));

        $this->assertSame('10.00', $original->toDecimalString(), 'Money must be immutable.');
        $this->assertNotSame($original, $result);
    }
}
