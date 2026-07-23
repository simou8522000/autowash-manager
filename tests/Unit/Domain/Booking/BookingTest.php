<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Booking;

use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Booking\Event\BookingCreated;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Vehicle\VehicleId;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Creation, derived values, identity and the creation event.
 *
 * Lifecycle transitions and in-place mutations live in BookingLifecycleTest.
 *
 * @covers \AutoWashManager\Domain\Booking\Booking
 */
final class BookingTest extends TestCase
{
    private const START = '2026-08-01 09:00:00';

    // ---------------------------------------------------------------------
    // Creation
    // ---------------------------------------------------------------------

    public function testANewBookingIsScheduledAndNotPersisted(): void
    {
        $booking = $this->newBooking();

        $this->assertSame(BookingStatus::Scheduled, $booking->status());
        $this->assertFalse($booking->isPersisted());
        $this->assertNull($booking->id());
    }

    public function testTheRelationshipsAndReferenceAreExposed(): void
    {
        $booking = $this->newBooking();

        $this->assertSame(1, $booking->branchId()->toInt());
        $this->assertSame(2, $booking->customerId()->toInt());
        $this->assertSame(3, $booking->vehicleId()->toInt());
        $this->assertSame('BK-000123', $booking->reference()->value);
    }

    public function testTimestampsAreSetAndEqualOnCreation(): void
    {
        $now     = new DateTimeImmutable('2026-07-24 12:00:00', new DateTimeZone('UTC'));
        $booking = $this->newBooking(now: $now);

        $this->assertSame($now->getTimestamp(), $booking->createdAt()->getTimestamp());
        $this->assertSame($now->getTimestamp(), $booking->updatedAt()->getTimestamp());
        $this->assertSame('UTC', $booking->createdAt()->getTimezone()->getName());
    }

    // ---------------------------------------------------------------------
    // Derived values — window and total
    // ---------------------------------------------------------------------

    public function testWindowStartsAtTheGivenInstant(): void
    {
        $booking = $this->newBooking();

        $this->assertSame(
            '2026-08-01T09:00:00+00:00',
            $booking->window()->start->format(DATE_ATOM)
        );
    }

    public function testWindowDurationIsTheSumOfLineDurationsTimesQuantity(): void
    {
        // 30 x 1 = 30, plus 15 x 2 = 30, so 60 minutes in total.
        $booking = $this->newBooking([
            $this->line(duration: 30, quantity: 1),
            $this->line(serviceId: 2, duration: 15, quantity: 2),
        ]);

        $this->assertSame(60, $booking->durationInMinutes());
        $this->assertSame(
            '2026-08-01T10:00:00+00:00',
            $booking->window()->end->format(DATE_ATOM)
        );
    }

    public function testTotalIsTheSumOfLineTotals(): void
    {
        // 5000 x 1, plus 2500 x 2 = 10000 minor units.
        $booking = $this->newBooking([
            $this->line(minorUnits: 5000, quantity: 1),
            $this->line(serviceId: 2, minorUnits: 2500, quantity: 2),
        ]);

        $this->assertSame(10000, $booking->total()->minorUnits);
    }

    public function testTotalCarriesTheLineCurrency(): void
    {
        $booking = $this->newBooking([$this->line(currency: 'JPY')]);

        $this->assertSame('JPY', $booking->total()->currency->code);
    }

    public function testAStartInAnotherTimezoneIsConvertedToUtc(): void
    {
        $booking = $this->newBooking(
            start: new DateTimeImmutable('2026-08-01 12:00:00', new DateTimeZone('Asia/Riyadh'))
        );

        // Riyadh is UTC+3, so 12:00 local is 09:00 UTC.
        $this->assertSame(
            '2026-08-01T09:00:00+00:00',
            $booking->window()->start->format(DATE_ATOM)
        );
    }

    // ---------------------------------------------------------------------
    // Invariants at creation
    // ---------------------------------------------------------------------

    public function testABookingMustHaveAtLeastOneLine(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('at least one line');

        $this->newBooking([]);
    }

    public function testLinesMixingCurrenciesAreRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->newBooking([
            $this->line(currency: 'SAR'),
            $this->line(serviceId: 2, currency: 'USD'),
        ]);
    }

    public function testLineCountAndLinesAreExposed(): void
    {
        $booking = $this->newBooking([
            $this->line(),
            $this->line(serviceId: 2),
        ]);

        $this->assertSame(2, $booking->lineCount());
        $this->assertCount(2, $booking->lines());
    }

    // ---------------------------------------------------------------------
    // Notes
    // ---------------------------------------------------------------------

    public function testNotesAreTrimmed(): void
    {
        $booking = $this->newBooking(notes: '   please use the soft brush   ');

        $this->assertSame('please use the soft brush', $booking->notes());
    }

    public function testBlankNotesBecomeNull(): void
    {
        $this->assertNull($this->newBooking(notes: '     ')->notes());
        $this->assertNull($this->newBooking(notes: null)->notes());
    }

    public function testOverlongNotesAreCapped(): void
    {
        $booking = $this->newBooking(notes: str_repeat('a', 6000));

        $this->assertNotNull($booking->notes());
        $this->assertSame(5000, mb_strlen($booking->notes()));
    }

    // ---------------------------------------------------------------------
    // Identity
    // ---------------------------------------------------------------------

    public function testRequireIdThrowsBeforePersistence(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('has not been persisted');

        $this->newBooking()->requireId();
    }

    public function testAssignIdMakesTheBookingPersisted(): void
    {
        $booking = $this->newBooking();
        $booking->assignId(BookingId::fromInt(77));

        $this->assertTrue($booking->isPersisted());
        $this->assertSame(77, $booking->requireId()->toInt());
    }

    public function testAnIdentifierCannotBeReassigned(): void
    {
        $booking = $this->newBooking();
        $booking->assignId(BookingId::fromInt(1));

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('cannot be reassigned');

        $booking->assignId(BookingId::fromInt(2));
    }

    // ---------------------------------------------------------------------
    // Events
    // ---------------------------------------------------------------------

    public function testCreationRecordsExactlyOneBookingCreatedEvent(): void
    {
        $booking = $this->newBooking();

        $this->assertTrue($booking->hasRecordedEvents());

        $events = $booking->releaseEvents();

        $this->assertCount(1, $events);
        $this->assertInstanceOf(BookingCreated::class, $events[0]);
    }

    public function testReleasingEventsClearsTheBuffer(): void
    {
        $booking = $this->newBooking();
        $booking->releaseEvents();

        $this->assertFalse($booking->hasRecordedEvents());
        $this->assertSame([], $booking->releaseEvents());
    }

    public function testTheCreatedEventCarriesTheRelationshipIds(): void
    {
        $events  = $this->newBooking()->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(BookingCreated::class, $created);
        $this->assertSame(1, $created->branchId);
        $this->assertSame(2, $created->customerId);
        $this->assertSame(3, $created->vehicleId);
    }

    public function testTheCreatedEventHoldsAZeroIdBeforePersistence(): void
    {
        $events  = $this->newBooking()->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(BookingCreated::class, $created);
        $this->assertSame(0, $created->bookingId);
    }

    public function testAssignIdBackfillsTheCreatedEventWithTheRealId(): void
    {
        $booking = $this->newBooking();
        $booking->assignId(BookingId::fromInt(42));

        $events  = $booking->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(BookingCreated::class, $created);
        $this->assertSame(42, $created->bookingId);
        $this->assertSame(1, $created->branchId, 'Backfill must preserve the other fields.');
        $this->assertSame(2, $created->customerId);
        $this->assertSame(3, $created->vehicleId);
    }

    public function testTheCreatedEventNameAndPayloadAreStable(): void
    {
        $events  = $this->newBooking()->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(BookingCreated::class, $created);
        $this->assertSame('booking_created', $created->name());
        $this->assertSame(
            [
                'booking_id'  => 0,
                'branch_id'   => 1,
                'customer_id' => 2,
                'vehicle_id'  => 3,
            ],
            $created->payload()
        );
    }

    // ---------------------------------------------------------------------
    // Reconstitution
    // ---------------------------------------------------------------------

    public function testReconstituteRecordsNoEvents(): void
    {
        $booking = $this->reconstituted();

        $this->assertFalse($booking->hasRecordedEvents());
        $this->assertSame([], $booking->releaseEvents());
    }

    public function testReconstitutePreservesIdentityStatusAndTimestamps(): void
    {
        $created = new DateTimeImmutable('2026-01-01 08:00:00', new DateTimeZone('UTC'));
        $updated = new DateTimeImmutable('2026-02-02 09:30:00', new DateTimeZone('UTC'));

        $booking = $this->reconstituted(
            status: BookingStatus::Completed,
            createdAt: $created,
            updatedAt: $updated
        );

        $this->assertSame(9, $booking->requireId()->toInt());
        $this->assertSame(BookingStatus::Completed, $booking->status());
        $this->assertSame($created->getTimestamp(), $booking->createdAt()->getTimestamp());
        $this->assertSame($updated->getTimestamp(), $booking->updatedAt()->getTimestamp());
    }

    public function testReconstituteRecomputesWindowAndTotalFromTheLines(): void
    {
        // The aggregate is the source of truth: nothing about the window or the
        // total is read back from storage, so a drifted column cannot corrupt it.
        $booking = $this->reconstituted(lines: [
            $this->line(minorUnits: 1000, duration: 20, quantity: 3),
        ]);

        $this->assertSame(60, $booking->durationInMinutes());
        $this->assertSame(3000, $booking->total()->minorUnits);
    }

    public function testReconstituteStillEnforcesTheAtLeastOneLineInvariant(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->reconstituted(lines: []);
    }

    public function testAReconstitutedBookingCannotBeAssignedANewId(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->reconstituted()->assignId(BookingId::fromInt(123));
    }

    // ---------------------------------------------------------------------
    // Helpers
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

    /**
     * @param list<BookingLine>|null $lines
     */
    private function newBooking(
        ?array $lines = null,
        ?DateTimeImmutable $start = null,
        ?string $notes = null,
        ?DateTimeImmutable $now = null,
    ): Booking {
        return Booking::schedule(
            branchId: BranchId::fromInt(1),
            customerId: CustomerId::fromInt(2),
            vehicleId: VehicleId::fromInt(3),
            reference: BookingReference::fromString('BK-000123'),
            start: $start ?? new DateTimeImmutable(self::START, new DateTimeZone('UTC')),
            lines: $lines ?? [$this->line()],
            notes: $notes,
            now: $now,
        );
    }

    /**
     * @param list<BookingLine>|null $lines
     */
    private function reconstituted(
        BookingStatus $status = BookingStatus::Scheduled,
        ?array $lines = null,
        ?DateTimeImmutable $createdAt = null,
        ?DateTimeImmutable $updatedAt = null,
    ): Booking {
        $moment = new DateTimeImmutable(self::START, new DateTimeZone('UTC'));

        return Booking::reconstitute(
            id: BookingId::fromInt(9),
            branchId: BranchId::fromInt(1),
            customerId: CustomerId::fromInt(2),
            vehicleId: VehicleId::fromInt(3),
            reference: BookingReference::fromString('BK-000123'),
            status: $status,
            start: $moment,
            notes: null,
            lines: $lines ?? [$this->line()],
            createdAt: $createdAt ?? $moment,
            updatedAt: $updatedAt ?? $moment,
        );
    }
}
