<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Booking;

use AutoWashManager\Core\Event\DeferringEventDispatcher;
use AutoWashManager\Database\Transaction\TransactionManager;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Booking\Event\BookingCancelled;
use AutoWashManager\Domain\Booking\Event\BookingCreated;
use AutoWashManager\Domain\Booking\Event\BookingLinesChanged;
use AutoWashManager\Domain\Booking\Event\BookingStarted;
use AutoWashManager\Domain\Booking\Exception\BookingNotFoundException;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Infrastructure\Persistence\Booking\BookingMapper;
use AutoWashManager\Infrastructure\Persistence\Booking\WpdbBookingRepository;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Integration tests for the booking repository over real SQL.
 *
 * The whole point of this suite is the two-table aggregate: that a booking and
 * its lines are written atomically, read back whole, and synchronised correctly
 * when the line-up changes.
 *
 * Wires real collaborators — real TransactionManager, real
 * DeferringEventDispatcher — so the post-commit event guarantee (ADR-010) is
 * exercised rather than assumed.
 *
 * @covers \AutoWashManager\Infrastructure\Persistence\Booking\WpdbBookingRepository
 * @covers \AutoWashManager\Infrastructure\Persistence\Booking\BookingMapper
 */
final class WpdbBookingRepositoryIntegrationTest extends IntegrationTestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;
    private const CUSTOMER = 10;
    private const VEHICLE = 20;

    private WpdbBookingRepository $repository;
    private RecordingDispatcher $committed;
    private TransactionManager $transactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createBookingTables();

        $this->committed = new RecordingDispatcher();
        $deferring       = new DeferringEventDispatcher($this->committed);
        $logger          = new NullLogger();

        $this->transactions = new TransactionManager($this->wpdb, $deferring, $logger);

        $this->repository = new WpdbBookingRepository(
            $this->wpdb,
            $logger,
            new BookingMapper(),
            $deferring,
            $this->transactions,
        );
    }

    // ---------------------------------------------------------------------
    // Insert
    // ---------------------------------------------------------------------

    public function testSavingANewBookingAssignsAnIdentifier(): void
    {
        $booking = $this->newBooking();

        $this->repository->save($booking);

        $this->assertTrue($booking->isPersisted());
        $this->assertGreaterThan(0, $booking->requireId()->toInt());
    }

    public function testANewBookingIsReadBackWithAllItsFields(): void
    {
        $booking = $this->newBooking(notes: 'soft brush only');
        $this->repository->save($booking);

        $loaded = $this->repository->get($booking->requireId());

        $this->assertSame(self::BRANCH, $loaded->branchId()->toInt());
        $this->assertSame(self::CUSTOMER, $loaded->customerId()->toInt());
        $this->assertSame(self::VEHICLE, $loaded->vehicleId()->toInt());
        $this->assertSame('BK-000001', $loaded->reference()->value);
        $this->assertSame(BookingStatus::Scheduled, $loaded->status());
        $this->assertSame('soft brush only', $loaded->notes());
    }

    public function testNullNotesRoundTrip(): void
    {
        $booking = $this->newBooking();
        $this->repository->save($booking);

        $this->assertNull($this->repository->get($booking->requireId())->notes());
    }

    public function testTheScheduledWindowRoundTripsInUtc(): void
    {
        $booking = $this->newBooking();
        $this->repository->save($booking);

        $window = $this->repository->get($booking->requireId())->window();

        $this->assertSame('2026-08-01T09:00:00+00:00', $window->start->format(DATE_ATOM));
        $this->assertSame('2026-08-01T09:30:00+00:00', $window->end->format(DATE_ATOM));
        $this->assertSame('UTC', $window->start->getTimezone()->getName());
    }

    public function testTimestampsRoundTrip(): void
    {
        $now     = new DateTimeImmutable('2026-07-24 06:15:00', new DateTimeZone('UTC'));
        $booking = $this->newBooking(now: $now);
        $this->repository->save($booking);

        $loaded = $this->repository->get($booking->requireId());

        $this->assertSame($now->getTimestamp(), $loaded->createdAt()->getTimestamp());
        $this->assertSame($now->getTimestamp(), $loaded->updatedAt()->getTimestamp());
    }

    // ---------------------------------------------------------------------
    // Lines — persistence and reconstitution
    // ---------------------------------------------------------------------

    public function testLinesArePersistedAndReadBackInOrder(): void
    {
        $booking = $this->newBooking([
            $this->line(serviceId: 1, name: 'Exterior Wash', minorUnits: 5000, duration: 30),
            $this->line(serviceId: 2, name: 'Interior Clean', minorUnits: 2500, duration: 15, quantity: 2),
        ]);
        $this->repository->save($booking);

        $lines = $this->repository->get($booking->requireId())->lines();

        $this->assertCount(2, $lines);
        $this->assertSame('Exterior Wash', $lines[0]->name());
        $this->assertSame('Interior Clean', $lines[1]->name());
        $this->assertSame(2, $lines[1]->quantity());
        $this->assertSame(2500, $lines[1]->unitPrice()->minorUnits);
        $this->assertSame('SAR', $lines[1]->currency()->code);
    }

    public function testDerivedValuesAreRecomputedFromThePersistedLines(): void
    {
        $booking = $this->newBooking([
            $this->line(minorUnits: 5000, duration: 30),
            $this->line(serviceId: 2, minorUnits: 2500, duration: 15, quantity: 2),
        ]);
        $this->repository->save($booking);

        $loaded = $this->repository->get($booking->requireId());

        $this->assertSame(60, $loaded->durationInMinutes());
        $this->assertSame(10000, $loaded->total()->minorUnits);
        $this->assertSame('SAR', $loaded->total()->currency->code);
    }

    public function testTheDerivedColumnsAreWrittenForQuerying(): void
    {
        $booking = $this->newBooking([$this->line(minorUnits: 7500, duration: 45)]);
        $this->repository->save($booking);

        $row = $this->bookingRow($booking->requireId()->toInt());

        $this->assertSame(45, (int) $row['duration_minutes']);
        $this->assertSame(7500, (int) $row['total_minor_units']);
        $this->assertSame('SAR', $row['currency']);
    }

    // ---------------------------------------------------------------------
    // Line synchronisation
    // ---------------------------------------------------------------------

    public function testReplacingWithMoreLinesInsertsTheNewOnes(): void
    {
        $booking = $this->newBooking([$this->line()]);
        $this->repository->save($booking);

        $booking->replaceLines([
            $this->line(),
            $this->line(serviceId: 2, name: 'Wax', minorUnits: 3000, duration: 20),
        ]);
        $this->repository->save($booking);

        $lines = $this->repository->get($booking->requireId())->lines();

        $this->assertCount(2, $lines);
        $this->assertSame('Wax', $lines[1]->name());
        $this->assertSame(2, $this->lineRowCount($booking->requireId()->toInt()));
    }

    public function testReplacingWithFewerLinesDeletesTheSurplus(): void
    {
        $booking = $this->newBooking([
            $this->line(),
            $this->line(serviceId: 2, name: 'Wax', minorUnits: 3000, duration: 20),
            $this->line(serviceId: 3, name: 'Polish', minorUnits: 4000, duration: 25),
        ]);
        $this->repository->save($booking);
        $this->assertSame(3, $this->lineRowCount($booking->requireId()->toInt()));

        $booking->replaceLines([$this->line()]);
        $this->repository->save($booking);

        $this->assertCount(1, $this->repository->get($booking->requireId())->lines());
        $this->assertSame(
            1,
            $this->lineRowCount($booking->requireId()->toInt()),
            'Surplus child rows must be deleted, not orphaned.'
        );
    }

    public function testAChangedLineIsUpdatedInPlaceRatherThanReinserted(): void
    {
        $booking = $this->newBooking([
            $this->line(),
            $this->line(serviceId: 2, name: 'Wax', minorUnits: 3000, duration: 20),
        ]);
        $this->repository->save($booking);

        $idsBefore = $this->lineRowIds($booking->requireId()->toInt());

        $booking->replaceLines([
            $this->line(),
            $this->line(serviceId: 2, name: 'Premium Wax', minorUnits: 4500, duration: 20),
        ]);
        $this->repository->save($booking);

        $idsAfter = $this->lineRowIds($booking->requireId()->toInt());

        $this->assertSame($idsBefore, $idsAfter, 'Row ids must be stable: this is an UPDATE, not delete-and-reinsert.');

        $lines = $this->repository->get($booking->requireId())->lines();
        $this->assertSame('Premium Wax', $lines[1]->name());
        $this->assertSame(4500, $lines[1]->unitPrice()->minorUnits);
    }

    public function testShrinkingThenGrowingLeavesNoStaleRows(): void
    {
        $booking = $this->newBooking([
            $this->line(),
            $this->line(serviceId: 2, name: 'Wax', minorUnits: 3000, duration: 20),
            $this->line(serviceId: 3, name: 'Polish', minorUnits: 4000, duration: 25),
        ]);
        $this->repository->save($booking);

        $booking->replaceLines([$this->line()]);
        $this->repository->save($booking);

        $booking->replaceLines([
            $this->line(),
            $this->line(serviceId: 9, name: 'Engine Bay', minorUnits: 6000, duration: 40),
        ]);
        $this->repository->save($booking);

        $lines = $this->repository->get($booking->requireId())->lines();

        $this->assertCount(2, $lines);
        $this->assertSame('Engine Bay', $lines[1]->name());
        $this->assertSame(2, $this->lineRowCount($booking->requireId()->toInt()));
    }

    public function testTheStoredTotalFollowsALineChange(): void
    {
        $booking = $this->newBooking([$this->line(minorUnits: 5000, duration: 30)]);
        $this->repository->save($booking);

        $booking->replaceLines([$this->line(minorUnits: 1000, duration: 10, quantity: 3)]);
        $this->repository->save($booking);

        $row = $this->bookingRow($booking->requireId()->toInt());

        $this->assertSame(3000, (int) $row['total_minor_units']);
        $this->assertSame(30, (int) $row['duration_minutes']);
        $this->assertSame('2026-08-01 09:30:00', $row['scheduled_end']);
    }

    // ---------------------------------------------------------------------
    // Update
    // ---------------------------------------------------------------------

    public function testAStatusChangeIsPersisted(): void
    {
        $booking = $this->newBooking();
        $this->repository->save($booking);

        $booking->start();
        $this->repository->save($booking);

        $this->assertSame(BookingStatus::InProgress, $this->repository->get($booking->requireId())->status());
    }

    public function testUpdatingDoesNotCreateASecondRow(): void
    {
        $booking = $this->newBooking();
        $this->repository->save($booking);
        $booking->start();
        $this->repository->save($booking);

        $this->assertSame(1, $this->repository->countAll(BranchId::fromInt(self::BRANCH)));
    }

    public function testARescheduleIsPersisted(): void
    {
        $booking = $this->newBooking();
        $this->repository->save($booking);

        $booking->reschedule(new DateTimeImmutable('2026-08-05 13:00:00', new DateTimeZone('UTC')));
        $this->repository->save($booking);

        $this->assertSame(
            '2026-08-05T13:00:00+00:00',
            $this->repository->get($booking->requireId())->window()->start->format(DATE_ATOM)
        );
    }

    // ---------------------------------------------------------------------
    // Events — released only after commit
    // ---------------------------------------------------------------------

    public function testTheCreatedEventIsReleasedAfterCommitWithTheRealId(): void
    {
        $booking = $this->newBooking();
        $this->repository->save($booking);

        $this->assertSame([BookingCreated::class], $this->committed->dispatchedClasses());

        $event = $this->committed->dispatched[0];
        $this->assertInstanceOf(BookingCreated::class, $event);
        $this->assertSame($booking->requireId()->toInt(), $event->bookingId);
    }

    public function testTransitionEventsAreReleased(): void
    {
        $booking = $this->newBooking();
        $this->repository->save($booking);
        $booking->start();
        $this->repository->save($booking);
        $booking->cancel();
        $this->repository->save($booking);

        $this->assertSame(
            [BookingCreated::class, BookingStarted::class, BookingCancelled::class],
            $this->committed->dispatchedClasses()
        );
    }

    public function testALineChangeReleasesItsEvent(): void
    {
        $booking = $this->newBooking();
        $this->repository->save($booking);
        $this->committed->dispatched = [];

        $booking->replaceLines([$this->line(minorUnits: 9999)]);
        $this->repository->save($booking);

        $this->assertSame([BookingLinesChanged::class], $this->committed->dispatchedClasses());
    }

    public function testEventsAreHeldUntilAnOuterTransactionCommits(): void
    {
        $booking = $this->newBooking();

        $this->transactions->begin();
        $this->repository->save($booking);

        $this->assertSame([], $this->committed->dispatched, 'Nothing may escape before the outer commit.');

        $this->transactions->commit();

        $this->assertSame([BookingCreated::class], $this->committed->dispatchedClasses());
    }

    public function testEventsAreDiscardedWhenAnOuterTransactionRollsBack(): void
    {
        $booking = $this->newBooking();

        $this->transactions->begin();
        $this->repository->save($booking);
        $this->transactions->rollback();

        $this->assertSame([], $this->committed->dispatched);
        $this->assertSame(0, $this->repository->countAll(BranchId::fromInt(self::BRANCH)));
    }

    public function testARolledBackBookingLeavesNoLines(): void
    {
        $booking = $this->newBooking([$this->line(), $this->line(serviceId: 2, name: 'Wax')]);

        $this->transactions->begin();
        $this->repository->save($booking);
        $this->transactions->rollback();

        $this->assertSame(0, $this->lineRowCount($booking->requireId()->toInt()));
    }

    public function testTheAggregateHasNoBufferedEventsAfterASave(): void
    {
        $booking = $this->newBooking();
        $this->repository->save($booking);

        $this->assertFalse($booking->hasRecordedEvents());
    }

    // ---------------------------------------------------------------------
    // Reading — by id and by reference
    // ---------------------------------------------------------------------

    public function testFindReturnsNullForAnUnknownId(): void
    {
        $this->assertNull($this->repository->find(BookingId::fromInt(999)));
    }

    public function testGetThrowsForAnUnknownId(): void
    {
        $this->expectException(BookingNotFoundException::class);

        $this->repository->get(BookingId::fromInt(999));
    }

    public function testReferenceExistsIsBranchScoped(): void
    {
        $this->repository->save($this->newBooking());

        $reference = BookingReference::fromString('BK-000001');

        $this->assertTrue($this->repository->referenceExists(BranchId::fromInt(self::BRANCH), $reference));
        $this->assertFalse($this->repository->referenceExists(BranchId::fromInt(self::OTHER_BRANCH), $reference));
    }

    public function testReferenceExistsIsFalseForAnUnusedReference(): void
    {
        $this->repository->save($this->newBooking());

        $this->assertFalse($this->repository->referenceExists(
            BranchId::fromInt(self::BRANCH),
            BookingReference::fromString('BK-999999')
        ));
    }

    public function testFindByReferenceReturnsTheAggregateWithItsLines(): void
    {
        $this->repository->save($this->newBooking([
            $this->line(),
            $this->line(serviceId: 2, name: 'Wax', minorUnits: 3000, duration: 20),
        ]));

        $found = $this->repository->findByReference(
            BranchId::fromInt(self::BRANCH),
            BookingReference::fromString('BK-000001')
        );

        $this->assertNotNull($found);
        $this->assertCount(2, $found->lines());
    }

    public function testFindByReferenceIsBranchScoped(): void
    {
        $this->repository->save($this->newBooking());

        $this->assertNull($this->repository->findByReference(
            BranchId::fromInt(self::OTHER_BRANCH),
            BookingReference::fromString('BK-000001')
        ));
    }

    // ---------------------------------------------------------------------
    // Collections
    // ---------------------------------------------------------------------

    public function testFindAllIsBranchScoped(): void
    {
        $this->repository->save($this->newBooking(reference: 'BK-000001'));
        $this->repository->save($this->newBooking(reference: 'BK-000002', branchId: self::OTHER_BRANCH));

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(1, $page->total);
    }

    public function testEveryBookingInAPageCarriesItsLines(): void
    {
        $this->repository->save($this->newBooking(
            [$this->line(), $this->line(serviceId: 2, name: 'Wax', minorUnits: 3000, duration: 20)],
            reference: 'BK-000001'
        ));
        $this->repository->save($this->newBooking([$this->line()], reference: 'BK-000002'));

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertCount(2, $page->items);
        $this->assertCount(2, $page->items[0]->lines());
        $this->assertCount(1, $page->items[1]->lines());
    }

    public function testAPageIsOrderedByScheduledStart(): void
    {
        $this->repository->save($this->newBooking(
            reference: 'BK-000001',
            start: new DateTimeImmutable('2026-08-03 09:00:00', new DateTimeZone('UTC'))
        ));
        $this->repository->save($this->newBooking(
            reference: 'BK-000002',
            start: new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC'))
        ));

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame('BK-000002', $page->items[0]->reference()->value);
        $this->assertSame('BK-000001', $page->items[1]->reference()->value);
    }

    public function testPaginationLimitsThePageButReportsTheTotal(): void
    {
        $this->repository->save($this->newBooking(reference: 'BK-000001'));
        $this->repository->save($this->newBooking(reference: 'BK-000002'));
        $this->repository->save($this->newBooking(reference: 'BK-000003'));

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::of(2, 1));

        $this->assertCount(2, $page->items);
        $this->assertSame(3, $page->total);
        $this->assertTrue($page->hasMore());
    }

    public function testFindForCustomerFiltersAndScopes(): void
    {
        $this->repository->save($this->newBooking(reference: 'BK-000001'));
        $this->repository->save($this->newBooking(reference: 'BK-000002', customerId: 99));

        $page = $this->repository->findForCustomer(
            BranchId::fromInt(self::BRANCH),
            CustomerId::fromInt(self::CUSTOMER),
            Pagination::firstPage()
        );

        $this->assertSame(1, $page->total);
        $this->assertSame('BK-000001', $page->items[0]->reference()->value);
    }

    public function testFindForVehicleFiltersAndScopes(): void
    {
        $this->repository->save($this->newBooking(reference: 'BK-000001'));
        $this->repository->save($this->newBooking(reference: 'BK-000002', vehicleId: 77));

        $page = $this->repository->findForVehicle(
            BranchId::fromInt(self::BRANCH),
            VehicleId::fromInt(77),
            Pagination::firstPage()
        );

        $this->assertSame(1, $page->total);
        $this->assertSame('BK-000002', $page->items[0]->reference()->value);
    }

    public function testCountsAreBranchScoped(): void
    {
        $this->repository->save($this->newBooking(reference: 'BK-000001'));
        $this->repository->save($this->newBooking(reference: 'BK-000002'));
        $this->repository->save($this->newBooking(reference: 'BK-000003', branchId: self::OTHER_BRANCH));

        $this->assertSame(2, $this->repository->countAll(BranchId::fromInt(self::BRANCH)));
        $this->assertSame(1, $this->repository->countAll(BranchId::fromInt(self::OTHER_BRANCH)));
        $this->assertSame(
            2,
            $this->repository->countForCustomer(BranchId::fromInt(self::BRANCH), CustomerId::fromInt(self::CUSTOMER))
        );
    }

    // ---------------------------------------------------------------------
    // The defining query
    // ---------------------------------------------------------------------

    public function testFindScheduledBetweenReturnsBookingsInTheWindow(): void
    {
        $this->saveAt('BK-000001', '2026-08-01 09:00:00');
        $this->saveAt('BK-000002', '2026-08-02 09:00:00');
        $this->saveAt('BK-000003', '2026-08-09 09:00:00');

        $page = $this->repository->findScheduledBetween(
            BranchId::fromInt(self::BRANCH),
            [],
            $this->range('2026-08-01 00:00:00', '2026-08-03 00:00:00'),
            Pagination::firstPage()
        );

        $this->assertSame(2, $page->total);
    }

    public function testFindScheduledBetweenIsHalfOpenOnTheEnd(): void
    {
        $this->saveAt('BK-000001', '2026-08-03 00:00:00');

        $page = $this->repository->findScheduledBetween(
            BranchId::fromInt(self::BRANCH),
            [],
            $this->range('2026-08-01 00:00:00', '2026-08-03 00:00:00'),
            Pagination::firstPage()
        );

        $this->assertSame(0, $page->total, 'A booking starting exactly at the range end belongs to the next window.');
    }

    public function testFindScheduledBetweenIsInclusiveOfTheStart(): void
    {
        $this->saveAt('BK-000001', '2026-08-01 00:00:00');

        $page = $this->repository->findScheduledBetween(
            BranchId::fromInt(self::BRANCH),
            [],
            $this->range('2026-08-01 00:00:00', '2026-08-03 00:00:00'),
            Pagination::firstPage()
        );

        $this->assertSame(1, $page->total);
    }

    public function testFindScheduledBetweenFiltersByStatus(): void
    {
        $scheduled = $this->saveAt('BK-000001', '2026-08-01 09:00:00');
        $started   = $this->saveAt('BK-000002', '2026-08-01 11:00:00');

        $started->start();
        $this->repository->save($started);

        $page = $this->repository->findScheduledBetween(
            BranchId::fromInt(self::BRANCH),
            [BookingStatus::InProgress],
            $this->range('2026-08-01 00:00:00', '2026-08-02 00:00:00'),
            Pagination::firstPage()
        );

        $this->assertSame(1, $page->total);
        $this->assertSame('BK-000002', $page->items[0]->reference()->value);
        $this->assertSame(BookingStatus::Scheduled, $this->repository->get($scheduled->requireId())->status());
    }

    public function testFindScheduledBetweenAcceptsSeveralStatuses(): void
    {
        $this->saveAt('BK-000001', '2026-08-01 09:00:00');
        $cancelled = $this->saveAt('BK-000002', '2026-08-01 11:00:00');
        $cancelled->cancel();
        $this->repository->save($cancelled);

        $page = $this->repository->findScheduledBetween(
            BranchId::fromInt(self::BRANCH),
            [BookingStatus::Scheduled, BookingStatus::Cancelled],
            $this->range('2026-08-01 00:00:00', '2026-08-02 00:00:00'),
            Pagination::firstPage()
        );

        $this->assertSame(2, $page->total);
    }

    public function testFindScheduledBetweenIsBranchScoped(): void
    {
        $this->saveAt('BK-000001', '2026-08-01 09:00:00');
        $this->repository->save($this->newBooking(
            reference: 'BK-000002',
            branchId: self::OTHER_BRANCH,
            start: new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC'))
        ));

        $page = $this->repository->findScheduledBetween(
            BranchId::fromInt(self::BRANCH),
            [],
            $this->range('2026-08-01 00:00:00', '2026-08-02 00:00:00'),
            Pagination::firstPage()
        );

        $this->assertSame(1, $page->total);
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
        string $reference = 'BK-000001',
        int $branchId = self::BRANCH,
        int $customerId = self::CUSTOMER,
        int $vehicleId = self::VEHICLE,
        ?DateTimeImmutable $start = null,
        ?string $notes = null,
        ?DateTimeImmutable $now = null,
    ): Booking {
        return Booking::schedule(
            branchId: BranchId::fromInt($branchId),
            customerId: CustomerId::fromInt($customerId),
            vehicleId: VehicleId::fromInt($vehicleId),
            reference: BookingReference::fromString($reference),
            start: $start ?? new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC')),
            lines: $lines ?? [$this->line()],
            notes: $notes,
            now: $now,
        );
    }

    private function saveAt(string $reference, string $start): Booking
    {
        $booking = $this->newBooking(
            reference: $reference,
            start: new DateTimeImmutable($start, new DateTimeZone('UTC'))
        );

        $this->repository->save($booking);

        return $booking;
    }

    private function range(string $start, string $end): DateRange
    {
        $utc = new DateTimeZone('UTC');

        return DateRange::between(
            new DateTimeImmutable($start, $utc),
            new DateTimeImmutable($end, $utc)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function bookingRow(int $id): array
    {
        $table = $this->wpdb->prefix . 'awm_bookings';

        /** @var array<string, mixed>|null $row */
        $row = $this->wpdb->get_row(
            $this->wpdb->prepare("SELECT * FROM `{$table}` WHERE id = %d", $id),
            ARRAY_A
        );

        self::assertIsArray($row);

        return $row;
    }

    private function lineRowCount(int $bookingId): int
    {
        $table = $this->wpdb->prefix . 'awm_booking_items';

        return (int) $this->wpdb->get_var(
            $this->wpdb->prepare("SELECT COUNT(*) FROM `{$table}` WHERE booking_id = %d", $bookingId)
        );
    }

    /**
     * @return list<int>
     */
    private function lineRowIds(int $bookingId): array
    {
        $table = $this->wpdb->prefix . 'awm_booking_items';

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->wpdb->get_results(
            $this->wpdb->prepare(
                "SELECT id FROM `{$table}` WHERE booking_id = %d ORDER BY position ASC",
                $bookingId
            ),
            ARRAY_A
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }
}
