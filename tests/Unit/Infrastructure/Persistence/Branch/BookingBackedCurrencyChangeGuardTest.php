<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Infrastructure\Persistence\Branch;

use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Infrastructure\Persistence\Branch\BookingBackedCurrencyChangeGuard;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeBookingRepository;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * The guard's decision logic, isolated from SQL.
 *
 * The rule it enforces is one-way and blunt: a branch that has taken any booking
 * has stored minor-unit amounts whose meaning depends on its currency, so the
 * currency may never move again.
 *
 * @covers \AutoWashManager\Infrastructure\Persistence\Branch\BookingBackedCurrencyChangeGuard
 */
final class BookingBackedCurrencyChangeGuardTest extends TestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;

    private FakeBookingRepository $bookings;
    private BookingBackedCurrencyChangeGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bookings = new FakeBookingRepository();
        $this->guard    = new BookingBackedCurrencyChangeGuard($this->bookings);
    }

    public function testABranchWithNoBookingsMayStillChangeCurrency(): void
    {
        // The setup case that must keep working: a brand-new branch choosing its
        // currency before it has traded.
        $this->assertTrue($this->guard->allowsCurrencyChange(BranchId::fromInt(self::BRANCH)));
    }

    public function testASingleBookingClosesTheDoor(): void
    {
        $this->bookings->save($this->booking(self::BRANCH));

        $this->assertFalse($this->guard->allowsCurrencyChange(BranchId::fromInt(self::BRANCH)));
    }

    public function testManyBookingsStillRefuse(): void
    {
        for ($i = 0; $i < 25; ++$i) {
            $this->bookings->save($this->booking(self::BRANCH));
        }

        $this->assertFalse($this->guard->allowsCurrencyChange(BranchId::fromInt(self::BRANCH)));
    }

    public function testTheDecisionIsBranchScoped(): void
    {
        $this->bookings->save($this->booking(self::OTHER_BRANCH));

        $this->assertTrue(
            $this->guard->allowsCurrencyChange(BranchId::fromInt(self::BRANCH)),
            "Another branch's bookings must not freeze this branch's currency."
        );
        $this->assertFalse($this->guard->allowsCurrencyChange(BranchId::fromInt(self::OTHER_BRANCH)));
    }

    public function testACancelledBookingStillRefuses(): void
    {
        // countAll() is deliberately not status-filtered: a cancelled booking
        // still holds stored minor units and still appears in reporting, so it
        // is just as corruptible as a completed one.
        $this->bookings->save($this->booking(self::BRANCH, BookingStatus::Cancelled));

        $this->assertFalse($this->guard->allowsCurrencyChange(BranchId::fromInt(self::BRANCH)));
    }

    public function testANoShowBookingStillRefuses(): void
    {
        $this->bookings->save($this->booking(self::BRANCH, BookingStatus::NoShow));

        $this->assertFalse($this->guard->allowsCurrencyChange(BranchId::fromInt(self::BRANCH)));
    }

    public function testTheDecisionIsOneWay(): void
    {
        $branch = BranchId::fromInt(self::BRANCH);

        $this->assertTrue($this->guard->allowsCurrencyChange($branch));

        $this->bookings->save($this->booking(self::BRANCH));

        // There is no path back: a booking cannot be deleted (ADR-018), so once
        // this returns false it returns false forever.
        $this->assertFalse($this->guard->allowsCurrencyChange($branch));
        $this->assertFalse($this->guard->allowsCurrencyChange($branch));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function booking(int $branchId, BookingStatus $status = BookingStatus::Scheduled): Booking
    {
        $booking = Booking::schedule(
            branchId: BranchId::fromInt($branchId),
            customerId: CustomerId::fromInt(10),
            vehicleId: VehicleId::fromInt(20),
            reference: BookingReference::fromString('BK-000001'),
            start: new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC')),
            lines: [
                BookingLine::create(
                    serviceId: 1,
                    name: 'Exterior Wash',
                    unitPrice: Money::fromMinorUnits(5000, Currency::fromCode('SAR')),
                    durationMinutes: 30,
                    quantity: 1,
                ),
            ],
        );

        if (BookingStatus::Cancelled === $status) {
            $booking->cancel();
        }

        if (BookingStatus::NoShow === $status) {
            $booking->markNoShow();
        }

        return $booking;
    }
}
