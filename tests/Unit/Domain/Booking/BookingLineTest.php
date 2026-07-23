<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Booking;

use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWashManager\Domain\Booking\BookingLine
 */
final class BookingLineTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Creation and accessors
    // ---------------------------------------------------------------------

    public function testAValidLineExposesItsSnapshot(): void
    {
        $line = $this->line();

        $this->assertSame(1, $line->serviceId());
        $this->assertSame('Exterior Wash', $line->name());
        $this->assertSame(5000, $line->unitPrice()->minorUnits);
        $this->assertSame(30, $line->durationMinutes());
        $this->assertSame(1, $line->quantity());
    }

    public function testTheCurrencyComesFromTheUnitPrice(): void
    {
        $this->assertSame('SAR', $this->line()->currency()->code);
        $this->assertSame('JPY', $this->line(currency: 'JPY')->currency()->code);
    }

    // ---------------------------------------------------------------------
    // Name normalisation
    // ---------------------------------------------------------------------

    public function testTheNameIsTrimmedAndInnerWhitespaceCollapsed(): void
    {
        $this->assertSame('Full Valet', $this->line(name: "  Full \n  Valet  ")->name());
    }

    public function testAnOverlongNameIsCapped(): void
    {
        $line = $this->line(name: str_repeat('a', 200));

        $this->assertSame(150, mb_strlen($line->name()));
    }

    public function testAnEmptyNameIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('must not be empty');

        $this->line(name: '   ');
    }

    // ---------------------------------------------------------------------
    // Field validation
    // ---------------------------------------------------------------------

    public function testANonPositiveServiceIdIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('positive service id');

        $this->line(serviceId: 0);
    }

    public function testANegativeServiceIdIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->line(serviceId: -1);
    }

    public function testANegativePriceIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('must not be negative');

        $this->line(minorUnits: -1);
    }

    public function testAFreeServiceIsAllowed(): void
    {
        // Zero is legitimate — a complimentary or promotional service.
        $this->assertSame(0, $this->line(minorUnits: 0)->unitPrice()->minorUnits);
    }

    public function testAZeroDurationIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('at least one minute');

        $this->line(duration: 0);
    }

    public function testANegativeDurationIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->line(duration: -5);
    }

    public function testAZeroQuantityIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('at least one');

        $this->line(quantity: 0);
    }

    public function testANegativeQuantityIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->line(quantity: -2);
    }

    // ---------------------------------------------------------------------
    // Derived values
    // ---------------------------------------------------------------------

    public function testTotalDurationIsPerUnitDurationTimesQuantity(): void
    {
        $this->assertSame(90, $this->line(duration: 30, quantity: 3)->totalDurationMinutes());
    }

    public function testTotalIsUnitPriceTimesQuantity(): void
    {
        $total = $this->line(minorUnits: 2500, quantity: 4)->total();

        $this->assertSame(10000, $total->minorUnits);
        $this->assertSame('SAR', $total->currency->code);
    }

    public function testTotalOfASingleQuantityLineIsItsUnitPrice(): void
    {
        $this->assertSame(5000, $this->line(quantity: 1)->total()->minorUnits);
    }

    // ---------------------------------------------------------------------
    // Equality — the basis of the no-op check in replaceLines()
    // ---------------------------------------------------------------------

    public function testIdenticalLinesAreEqual(): void
    {
        $this->assertTrue($this->line()->equals($this->line()));
    }

    public function testLinesDifferingByServiceAreNotEqual(): void
    {
        $this->assertFalse($this->line()->equals($this->line(serviceId: 2)));
    }

    public function testLinesDifferingByNameAreNotEqual(): void
    {
        $this->assertFalse($this->line()->equals($this->line(name: 'Interior Clean')));
    }

    public function testLinesDifferingByPriceAreNotEqual(): void
    {
        $this->assertFalse($this->line()->equals($this->line(minorUnits: 5001)));
    }

    public function testLinesDifferingByCurrencyAreNotEqual(): void
    {
        $this->assertFalse($this->line()->equals($this->line(currency: 'USD')));
    }

    public function testLinesDifferingByDurationAreNotEqual(): void
    {
        $this->assertFalse($this->line()->equals($this->line(duration: 31)));
    }

    public function testLinesDifferingByQuantityAreNotEqual(): void
    {
        $this->assertFalse($this->line()->equals($this->line(quantity: 2)));
    }

    // ---------------------------------------------------------------------
    // Helper
    // ---------------------------------------------------------------------

    private function line(
        int $serviceId = 1,
        string $name = 'Exterior Wash',
        int $minorUnits = 5000,
        int $duration = 30,
        int $quantity = 1,
        string $currency = 'SAR',
    ): BookingLine {
        return BookingLine::create(
            serviceId: $serviceId,
            name: $name,
            unitPrice: Money::fromMinorUnits($minorUnits, Currency::fromCode($currency)),
            durationMinutes: $duration,
            quantity: $quantity,
        );
    }
}
