<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Branch;

use AutoWashManager\Core\Event\DeferringEventDispatcher;
use AutoWashManager\Database\Transaction\TransactionManager;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Shared\Timezone;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Infrastructure\Persistence\Booking\BookingMapper;
use AutoWashManager\Infrastructure\Persistence\Booking\WpdbBookingRepository;
use AutoWashManager\Infrastructure\Persistence\Branch\BookingBackedCurrencyChangeGuard;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The guard against real SQL, and the defect it exists to prevent, end to end.
 *
 * The unit tests prove the decision logic. These prove the two things a fake
 * cannot: that the count is a real branch-scoped query against a real table, and
 * that Branch::changeCurrency() actually refuses when it should — which is the
 * behaviour that was silently broken while NoFinancialRecordsGuard was bound.
 *
 * @covers \AutoWashManager\Infrastructure\Persistence\Branch\BookingBackedCurrencyChangeGuard
 */
final class BookingBackedCurrencyChangeGuardIntegrationTest extends IntegrationTestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;

    private WpdbBookingRepository $bookings;
    private BookingBackedCurrencyChangeGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();

        $logger     = new NullLogger();
        $dispatcher = new DeferringEventDispatcher(new RecordingDispatcher());

        $this->bookings = new WpdbBookingRepository(
            $this->wpdb,
            $logger,
            new BookingMapper(),
            $dispatcher,
            new TransactionManager($this->wpdb, $dispatcher, $logger),
        );

        $this->guard = new BookingBackedCurrencyChangeGuard($this->bookings);
    }

    // ---------------------------------------------------------------------
    // The guard over real SQL
    // ---------------------------------------------------------------------

    public function testAnEmptyBookingsTableAllowsTheChange(): void
    {
        $this->assertTrue($this->guard->allowsCurrencyChange(BranchId::fromInt(self::BRANCH)));
    }

    public function testAPersistedBookingRefusesTheChange(): void
    {
        $this->bookings->save($this->booking(self::BRANCH));

        $this->assertFalse($this->guard->allowsCurrencyChange(BranchId::fromInt(self::BRANCH)));
    }

    public function testTheCountIsBranchScopedInSql(): void
    {
        $this->bookings->save($this->booking(self::OTHER_BRANCH));

        $this->assertTrue($this->guard->allowsCurrencyChange(BranchId::fromInt(self::BRANCH)));
        $this->assertFalse($this->guard->allowsCurrencyChange(BranchId::fromInt(self::OTHER_BRANCH)));
    }

    public function testACancelledBookingStillRefusesOverRealSql(): void
    {
        $booking = $this->booking(self::BRANCH);
        $this->bookings->save($booking);

        $booking->cancel();
        $this->bookings->save($booking);

        $this->assertFalse(
            $this->guard->allowsCurrencyChange(BranchId::fromInt(self::BRANCH)),
            'A cancelled booking still holds stored minor units.'
        );
    }

    // ---------------------------------------------------------------------
    // The defect, end to end
    // ---------------------------------------------------------------------

    public function testABranchWithNoBookingsCanStillChangeCurrency(): void
    {
        $branch = $this->branch();

        $branch->changeCurrency(Currency::fromCode('USD'), $this->guard);

        $this->assertSame('USD', $branch->currency()->code);
    }

    public function testABranchWithBookingsIsRefusedTheCurrencyChange(): void
    {
        $this->bookings->save($this->booking(self::BRANCH));

        $branch = $this->branch();

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('already has financial');

        $branch->changeCurrency(Currency::fromCode('USD'), $this->guard);
    }

    public function testARefusedChangeLeavesTheCurrencyUntouched(): void
    {
        $this->bookings->save($this->booking(self::BRANCH));

        $branch = $this->branch();

        try {
            $branch->changeCurrency(Currency::fromCode('USD'), $this->guard);
        } catch (InvalidValueException) {
            // expected
        }

        $this->assertSame('SAR', $branch->currency()->code);
        $this->assertFalse($branch->hasRecordedEvents(), 'A refused change must record no event.');
    }

    public function testSettingTheSameCurrencyIsAlwaysPermitted(): void
    {
        // A no-op change never reaches the guard, so it stays legal even with
        // bookings — nothing is reinterpreted by setting SAR to SAR.
        $this->bookings->save($this->booking(self::BRANCH));

        $branch = $this->branch();
        $branch->changeCurrency(Currency::fromCode('SAR'), $this->guard);

        $this->assertSame('SAR', $branch->currency()->code);
    }

    public function testTheDoorClosesOnTheFirstBooking(): void
    {
        $branchId = BranchId::fromInt(self::BRANCH);

        $this->assertTrue($this->guard->allowsCurrencyChange($branchId));

        $this->bookings->save($this->booking(self::BRANCH));

        $this->assertFalse($this->guard->allowsCurrencyChange($branchId));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function branch(): Branch
    {
        $branch = Branch::create(
            slug: Slug::fromString('jeddah-north'),
            name: 'Jeddah North',
            timezone: Timezone::fromString('Asia/Riyadh'),
            currency: Currency::fromCode('SAR'),
        );

        $branch->assignId(BranchId::fromInt(self::BRANCH));
        $branch->releaseEvents();

        return $branch;
    }

    private function booking(int $branchId): Booking
    {
        return Booking::schedule(
            branchId: BranchId::fromInt($branchId),
            customerId: CustomerId::fromInt(10),
            vehicleId: VehicleId::fromInt(20),
            reference: BookingReference::fromString('BK-' . str_pad((string) $branchId, 6, '0', STR_PAD_LEFT)),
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
    }
}
