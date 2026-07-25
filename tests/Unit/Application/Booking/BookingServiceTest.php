<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Booking;

use AutoWashManager\Application\Booking\BookingService;
use AutoWashManager\Application\Booking\Command\CancelBooking;
use AutoWashManager\Application\Booking\Command\CompleteBooking;
use AutoWashManager\Application\Booking\Command\MarkBookingNoShow;
use AutoWashManager\Application\Booking\Command\RegisterBooking;
use AutoWashManager\Application\Booking\Command\ReplaceBookingLines;
use AutoWashManager\Application\Booking\Command\RescheduleBooking;
use AutoWashManager\Application\Booking\Command\StartBooking;
use AutoWashManager\Application\Booking\Exception\BookingValidationException;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Booking\Event\BookingCancelled;
use AutoWashManager\Domain\Booking\Event\BookingCompleted;
use AutoWashManager\Domain\Booking\Event\BookingCreated;
use AutoWashManager\Domain\Booking\Event\BookingLinesChanged;
use AutoWashManager\Domain\Booking\Event\BookingNoShow;
use AutoWashManager\Domain\Booking\Event\BookingRescheduled;
use AutoWashManager\Domain\Booking\Event\BookingStarted;
use AutoWashManager\Domain\Booking\Exception\BookingNotFoundException;
use AutoWashManager\Domain\Booking\Exception\BookingTransitionException;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Customer\Name\PersonName;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Shared\Timezone;
use AutoWashManager\Domain\Vehicle\Exception\VehicleNotFoundException;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleType;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeBookingRepository;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeBranchRepository;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeCustomerRepository;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeReferenceGenerator;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeVehicleRepository;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The application service's own responsibilities: cross-aggregate validation,
 * the past-date rule, transaction boundaries, reference generation and event
 * release orchestration.
 *
 * Aggregate-internal rules are NOT re-tested here — they belong to the Domain
 * suite. What is asserted is that the service delegates to the aggregate and does
 * not duplicate or bypass it.
 *
 * @covers \AutoWashManager\Application\Booking\BookingService
 * @covers \AutoWashManager\Application\Booking\Exception\BookingValidationException
 */
final class BookingServiceTest extends TestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;
    private const CUSTOMER = 10;
    private const OTHER_CUSTOMER = 11;
    private const VEHICLE = 20;
    private const NOW = '2026-08-01 08:00:00';
    private const START = '2026-08-01 09:00:00';

    private BookingService $service;
    private FakeBookingRepository $bookings;
    private FakeBranchRepository $branches;
    private FakeCustomerRepository $customers;
    private FakeVehicleRepository $vehicles;
    private FakeReferenceGenerator $references;
    private FakeTransaction $transaction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transaction = new FakeTransaction();
        $this->bookings    = new FakeBookingRepository($this->transaction);
        $this->branches    = new FakeBranchRepository();
        $this->customers   = new FakeCustomerRepository();
        $this->vehicles    = new FakeVehicleRepository();
        $this->references  = new FakeReferenceGenerator();

        $this->branches->add($this->branch(self::BRANCH));
        $this->customers->add($this->customer(self::CUSTOMER, self::BRANCH));
        $this->vehicles->add($this->vehicle(self::VEHICLE, self::BRANCH, self::CUSTOMER));

        $this->service = new BookingService(
            $this->bookings,
            $this->branches,
            $this->customers,
            $this->vehicles,
            $this->references,
            $this->transaction,
        );
    }

    // ---------------------------------------------------------------------
    // Register — happy path
    // ---------------------------------------------------------------------

    public function testRegisterReturnsTheAssignedIdentifier(): void
    {
        $id = $this->service->register($this->registerCommand(), $this->now());

        $this->assertSame(1, $id->toInt());
    }

    public function testRegisterPersistsTheBooking(): void
    {
        $id      = $this->service->register($this->registerCommand(), $this->now());
        $booking = $this->bookings->get($id);

        $this->assertSame(BookingStatus::Scheduled, $booking->status());
        $this->assertSame(self::BRANCH, $booking->branchId()->toInt());
        $this->assertSame(self::CUSTOMER, $booking->customerId()->toInt());
        $this->assertSame(self::VEHICLE, $booking->vehicleId()->toInt());
    }

    public function testTheBranchIsDerivedFromTheCustomerNotTheCaller(): void
    {
        // The command carries no branch at all; it must come from the customer.
        $this->customers->add($this->customer(self::OTHER_CUSTOMER, self::OTHER_BRANCH));
        $this->branches->add($this->branch(self::OTHER_BRANCH));
        $this->vehicles->add($this->vehicle(30, self::OTHER_BRANCH, self::OTHER_CUSTOMER));

        $id = $this->service->register(
            new RegisterBooking(
                customerId: CustomerId::fromInt(self::OTHER_CUSTOMER),
                vehicleId: VehicleId::fromInt(30),
                start: $this->start(),
                lines: [$this->line()],
            ),
            $this->now()
        );

        $this->assertSame(self::OTHER_BRANCH, $this->bookings->get($id)->branchId()->toInt());
    }

    public function testRegisterAsksTheGeneratorForAReferenceScopedToTheBranch(): void
    {
        $id = $this->service->register($this->registerCommand(), $this->now());

        $this->assertSame(1, $this->references->calls);
        $this->assertSame([self::BRANCH], $this->references->branchesAsked);
        $this->assertSame('BK-000001', $this->bookings->get($id)->reference()->value);
    }

    public function testRegisterPassesTheInjectedClockToTheAggregate(): void
    {
        $now = $this->now();
        $id  = $this->service->register($this->registerCommand(), $now);

        $this->assertSame(
            $now->getTimestamp(),
            $this->bookings->get($id)->createdAt()->getTimestamp()
        );
    }

    public function testRegisterDelegatesDerivedValuesToTheAggregate(): void
    {
        $id = $this->service->register(
            $this->registerCommand([
                $this->line(minorUnits: 5000, duration: 30),
                $this->line(serviceId: 2, minorUnits: 2500, duration: 15, quantity: 2),
            ]),
            $this->now()
        );

        $booking = $this->bookings->get($id);

        $this->assertSame(60, $booking->durationInMinutes());
        $this->assertSame(10000, $booking->total()->minorUnits);
    }

    // ---------------------------------------------------------------------
    // Register — past-date rule
    // ---------------------------------------------------------------------

    public function testABookingCannotStartInThePast(): void
    {
        $this->expectException(BookingValidationException::class);
        $this->expectExceptionMessage('cannot start in the past');

        $this->service->register(
            $this->registerCommand(start: new DateTimeImmutable('2026-08-01 07:59:59', new DateTimeZone('UTC'))),
            $this->now()
        );
    }

    public function testABookingStartingExactlyNowIsAllowed(): void
    {
        $now = $this->now();

        $id = $this->service->register($this->registerCommand(start: $now), $now);

        $this->assertSame(1, $id->toInt());
    }

    public function testThePastDateRuleComparesAcrossTimezones(): void
    {
        // 10:00 in Riyadh is 07:00 UTC — an hour before "now" despite the larger
        // wall-clock number. Comparing naively would let this through.
        $this->expectException(BookingValidationException::class);

        $this->service->register(
            $this->registerCommand(
                start: new DateTimeImmutable('2026-08-01 10:00:00', new DateTimeZone('Asia/Riyadh'))
            ),
            $this->now()
        );
    }

    public function testAPastStartIsRejectedBeforeAnythingIsPersisted(): void
    {
        try {
            $this->service->register(
                $this->registerCommand(start: new DateTimeImmutable('2020-01-01', new DateTimeZone('UTC'))),
                $this->now()
            );
        } catch (BookingValidationException) {
            // expected
        }

        $this->assertSame(0, $this->bookings->saveCount);
        $this->assertSame(0, $this->transaction->started);
        $this->assertSame(0, $this->references->calls, 'No reference should be burned on a rejected booking.');
    }

    // ---------------------------------------------------------------------
    // Register — cross-aggregate validation
    // ---------------------------------------------------------------------

    public function testAnUnknownCustomerIsRejected(): void
    {
        $this->expectException(CustomerNotFoundException::class);

        $this->service->register(
            $this->registerCommand(customerId: 999),
            $this->now()
        );
    }

    public function testAnUnknownVehicleIsRejected(): void
    {
        $this->expectException(VehicleNotFoundException::class);

        $this->service->register(
            $this->registerCommand(vehicleId: 999),
            $this->now()
        );
    }

    public function testAnInactiveBranchCannotTakeBookings(): void
    {
        $branch = $this->branch(self::BRANCH);
        $branch->deactivate();
        $this->branches->add($branch);

        $this->expectException(BookingValidationException::class);
        $this->expectExceptionMessage('not active and cannot take bookings');

        $this->service->register($this->registerCommand(), $this->now());
    }

    public function testAnInactiveCustomerCannotBook(): void
    {
        $customer = $this->customer(self::CUSTOMER, self::BRANCH);
        $customer->deactivate();
        $this->customers->add($customer);

        $this->expectException(BookingValidationException::class);
        $this->expectExceptionMessage('not active and cannot make a booking');

        $this->service->register($this->registerCommand(), $this->now());
    }

    public function testAnInactiveVehicleCannotBeBookedIn(): void
    {
        $vehicle = $this->vehicle(self::VEHICLE, self::BRANCH, self::CUSTOMER);
        $vehicle->deactivate();
        $this->vehicles->add($vehicle);

        $this->expectException(BookingValidationException::class);
        $this->expectExceptionMessage('not active and cannot be booked in');

        $this->service->register($this->registerCommand(), $this->now());
    }

    public function testAVehicleBelongingToAnotherCustomerIsRejected(): void
    {
        $this->customers->add($this->customer(self::OTHER_CUSTOMER, self::BRANCH));
        $this->vehicles->add($this->vehicle(30, self::BRANCH, self::OTHER_CUSTOMER));

        $this->expectException(BookingValidationException::class);
        $this->expectExceptionMessage('does not belong to customer');

        $this->service->register($this->registerCommand(vehicleId: 30), $this->now());
    }

    public function testAFailedCrossAggregateCheckPersistsNothing(): void
    {
        $this->customers->add($this->customer(self::OTHER_CUSTOMER, self::BRANCH));
        $this->vehicles->add($this->vehicle(30, self::BRANCH, self::OTHER_CUSTOMER));

        try {
            $this->service->register($this->registerCommand(vehicleId: 30), $this->now());
        } catch (BookingValidationException) {
            // expected
        }

        $this->assertSame(0, $this->bookings->saveCount);
        $this->assertSame(0, $this->transaction->started);
        $this->assertSame([], $this->bookings->released);
    }

    // ---------------------------------------------------------------------
    // Register — currency validation
    // ---------------------------------------------------------------------

    public function testLinesMustBePricedInTheBranchCurrency(): void
    {
        $this->expectException(BookingValidationException::class);
        $this->expectExceptionMessage('must be priced in the branch currency SAR');

        $this->service->register(
            $this->registerCommand([$this->line(currency: 'USD')]),
            $this->now()
        );
    }

    public function testASingleForeignCurrencyLineAmongCorrectOnesIsRejected(): void
    {
        $this->expectException(BookingValidationException::class);

        $this->service->register(
            $this->registerCommand([
                $this->line(),
                $this->line(serviceId: 2, currency: 'USD'),
            ]),
            $this->now()
        );
    }

    public function testTheEmptyLineRuleIsLeftToTheAggregate(): void
    {
        // The service must not duplicate a Domain invariant; it lets the
        // aggregate reject an empty line-up.
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('at least one line');

        $this->service->register($this->registerCommand([]), $this->now());
    }

    // ---------------------------------------------------------------------
    // Transaction behaviour
    // ---------------------------------------------------------------------

    public function testEverySaveHappensInsideATransaction(): void
    {
        $this->service->register($this->registerCommand(), $this->now());

        $this->assertSame(1, $this->transaction->started);
        $this->assertSame(1, $this->transaction->committed);
        $this->assertSame(0, $this->transaction->rolledBack);
        $this->assertSame([true], $this->bookings->activeDuringSave);
    }

    public function testTheTransactionIsClosedAfterTheWrite(): void
    {
        $this->service->register($this->registerCommand(), $this->now());

        $this->assertFalse($this->transaction->active);
    }

    public function testAFailingWriteRollsBackAndPropagates(): void
    {
        $this->bookings->failOnSave = new RuntimeException('database is on fire');

        try {
            $this->service->register($this->registerCommand(), $this->now());
            self::fail('The repository failure must propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('database is on fire', $e->getMessage());
        }

        $this->assertSame(1, $this->transaction->started);
        $this->assertSame(0, $this->transaction->committed);
        $this->assertSame(1, $this->transaction->rolledBack);
        $this->assertFalse($this->transaction->active);
    }

    public function testNoEventsAreReleasedWhenTheWriteFails(): void
    {
        $this->bookings->failOnSave = new RuntimeException('nope');

        try {
            $this->service->register($this->registerCommand(), $this->now());
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame([], $this->bookings->released);
    }

    // ---------------------------------------------------------------------
    // Event release orchestration
    // ---------------------------------------------------------------------

    public function testRegisterReleasesTheCreatedEventWithTheAssignedId(): void
    {
        $this->service->register($this->registerCommand(), $this->now());

        $this->assertSame([BookingCreated::class], $this->bookings->releasedClasses());

        $event = $this->bookings->released[0];
        $this->assertInstanceOf(BookingCreated::class, $event);
        $this->assertSame(1, $event->bookingId, 'The id must be backfilled before release.');
        $this->assertSame(self::BRANCH, $event->branchId);
    }

    public function testTheAggregateHasNoLeftoverEventsAfterAWrite(): void
    {
        $id = $this->service->register($this->registerCommand(), $this->now());

        $this->assertFalse($this->bookings->get($id)->hasRecordedEvents());
    }

    public function testTheServiceItselfDispatchesNothing(): void
    {
        // The service takes no dispatcher: every event reaches the outside world
        // through the repository, after the write (ADR-010).
        $this->service->register($this->registerCommand(), $this->now());

        $this->assertCount(1, $this->bookings->released);
        $this->assertSame([true], $this->bookings->activeDuringSave);
    }

    // ---------------------------------------------------------------------
    // Reschedule
    // ---------------------------------------------------------------------

    public function testRescheduleMovesTheBooking(): void
    {
        $id = $this->seedScheduled();

        $this->service->reschedule(
            new RescheduleBooking($id, new DateTimeImmutable('2026-08-02 14:00:00', new DateTimeZone('UTC'))),
            $this->now()
        );

        $this->assertSame(
            '2026-08-02T14:00:00+00:00',
            $this->bookings->get($id)->window()->start->format(DATE_ATOM)
        );
        $this->assertSame([BookingRescheduled::class], $this->bookings->releasedClasses());
    }

    public function testABookingCannotBeRescheduledIntoThePast(): void
    {
        $id = $this->seedScheduled();

        $this->expectException(BookingValidationException::class);
        $this->expectExceptionMessage('cannot start in the past');

        $this->service->reschedule(
            new RescheduleBooking($id, new DateTimeImmutable('2026-07-01 09:00:00', new DateTimeZone('UTC'))),
            $this->now()
        );
    }

    public function testAPastRescheduleIsRejectedBeforeLoadingOrSaving(): void
    {
        $id = $this->seedScheduled();

        try {
            $this->service->reschedule(
                new RescheduleBooking($id, new DateTimeImmutable('2020-01-01', new DateTimeZone('UTC'))),
                $this->now()
            );
        } catch (BookingValidationException) {
            // expected
        }

        $this->assertSame(0, $this->bookings->saveCount);
        $this->assertSame(0, $this->transaction->started);
    }

    public function testReschedulingANonExistentBookingIsRejected(): void
    {
        $this->expectException(BookingNotFoundException::class);

        $this->service->reschedule(
            new RescheduleBooking(
                BookingId::fromInt(404),
                new DateTimeImmutable('2026-08-02 14:00:00', new DateTimeZone('UTC'))
            ),
            $this->now()
        );
    }

    public function testTheScheduledOnlyRuleForReschedulingIsLeftToTheAggregate(): void
    {
        $id = $this->seedWithStatus(BookingStatus::InProgress);

        $this->expectException(BookingTransitionException::class);

        $this->service->reschedule(
            new RescheduleBooking($id, new DateTimeImmutable('2026-08-02 14:00:00', new DateTimeZone('UTC'))),
            $this->now()
        );
    }

    // ---------------------------------------------------------------------
    // Replace lines
    // ---------------------------------------------------------------------

    public function testReplaceLinesUpdatesTheTotalAndReleasesItsEvent(): void
    {
        $id = $this->seedScheduled();

        $this->service->replaceLines(
            new ReplaceBookingLines($id, [$this->line(minorUnits: 2000, duration: 10, quantity: 2)]),
            $this->now()
        );

        $booking = $this->bookings->get($id);

        $this->assertSame(4000, $booking->total()->minorUnits);
        $this->assertSame(20, $booking->durationInMinutes());
        $this->assertSame([BookingLinesChanged::class], $this->bookings->releasedClasses());
    }

    public function testReplaceLinesRunsInsideATransaction(): void
    {
        $id = $this->seedScheduled();

        $this->service->replaceLines(
            new ReplaceBookingLines($id, [$this->line(minorUnits: 111)]),
            $this->now()
        );

        $this->assertSame(1, $this->transaction->committed);
        $this->assertSame([true], $this->bookings->activeDuringSave);
    }

    public function testReplaceLinesLeavesTheCurrencyRuleToTheAggregate(): void
    {
        $id = $this->seedScheduled();

        $this->expectException(InvalidValueException::class);

        $this->service->replaceLines(
            new ReplaceBookingLines($id, [$this->line(currency: 'USD')]),
            $this->now()
        );
    }

    public function testReplaceLinesOnAStartedBookingIsRejected(): void
    {
        $id = $this->seedWithStatus(BookingStatus::InProgress);

        $this->expectException(BookingTransitionException::class);

        $this->service->replaceLines(
            new ReplaceBookingLines($id, [$this->line(minorUnits: 1)]),
            $this->now()
        );
    }

    // ---------------------------------------------------------------------
    // Status workflows
    // ---------------------------------------------------------------------

    public function testStartWorkflow(): void
    {
        $id = $this->seedScheduled();

        $this->service->start(new StartBooking($id), $this->now());

        $this->assertSame(BookingStatus::InProgress, $this->bookings->get($id)->status());
        $this->assertSame([BookingStarted::class], $this->bookings->releasedClasses());
        $this->assertSame(1, $this->transaction->committed);
    }

    public function testCompleteWorkflow(): void
    {
        $id = $this->seedWithStatus(BookingStatus::InProgress);

        $this->service->complete(new CompleteBooking($id), $this->now());

        $this->assertSame(BookingStatus::Completed, $this->bookings->get($id)->status());
        $this->assertSame([BookingCompleted::class], $this->bookings->releasedClasses());
    }

    public function testCancelWorkflowFromScheduled(): void
    {
        $id = $this->seedScheduled();

        $this->service->cancel(new CancelBooking($id), $this->now());

        $this->assertSame(BookingStatus::Cancelled, $this->bookings->get($id)->status());

        $event = $this->bookings->released[0];
        $this->assertInstanceOf(BookingCancelled::class, $event);
        $this->assertSame('scheduled', $event->previousStatus);
    }

    public function testCancelWorkflowFromInProgress(): void
    {
        $id = $this->seedWithStatus(BookingStatus::InProgress);

        $this->service->cancel(new CancelBooking($id), $this->now());

        $this->assertSame(BookingStatus::Cancelled, $this->bookings->get($id)->status());

        $event = $this->bookings->released[0];
        $this->assertInstanceOf(BookingCancelled::class, $event);
        $this->assertSame('in_progress', $event->previousStatus);
    }

    public function testNoShowWorkflow(): void
    {
        $id = $this->seedScheduled();

        $this->service->markNoShow(new MarkBookingNoShow($id), $this->now());

        $this->assertSame(BookingStatus::NoShow, $this->bookings->get($id)->status());
        $this->assertSame([BookingNoShow::class], $this->bookings->releasedClasses());
    }

    public function testIllegalTransitionsPropagateAndPersistNothing(): void
    {
        $id = $this->seedScheduled();

        try {
            $this->service->complete(new CompleteBooking($id), $this->now());
            self::fail('Completing a scheduled booking must be refused.');
        } catch (BookingTransitionException) {
            // expected
        }

        $this->assertSame(BookingStatus::Scheduled, $this->bookings->get($id)->status());
        $this->assertSame(0, $this->bookings->saveCount);
        $this->assertSame(0, $this->transaction->started);
        $this->assertSame([], $this->bookings->released);
    }

    public function testAllWorkflowsRejectAnUnknownBooking(): void
    {
        $missing = BookingId::fromInt(404);

        foreach (['start', 'complete', 'cancel', 'markNoShow'] as $workflow) {
            try {
                match ($workflow) {
                    'start'      => $this->service->start(new StartBooking($missing), $this->now()),
                    'complete'   => $this->service->complete(new CompleteBooking($missing), $this->now()),
                    'cancel'     => $this->service->cancel(new CancelBooking($missing), $this->now()),
                    'markNoShow' => $this->service->markNoShow(new MarkBookingNoShow($missing), $this->now()),
                };
                self::fail($workflow . '() must reject an unknown booking.');
            } catch (BookingNotFoundException $e) {
                $this->assertStringContainsString('404', $e->getMessage());
            }
        }
    }

    public function testTheInjectedClockDrivesTheUpdatedTimestamp(): void
    {
        $id    = $this->seedScheduled();
        $later = new DateTimeImmutable('2026-08-01 08:45:00', new DateTimeZone('UTC'));

        $this->service->start(new StartBooking($id), $later);

        $this->assertSame(
            $later->getTimestamp(),
            $this->bookings->get($id)->updatedAt()->getTimestamp()
        );
    }

    // ---------------------------------------------------------------------
    // persistIfChanged
    //
    // Every status transition either changes the status or throws, so those
    // always have an event to release. reschedule() and replaceLines() are the
    // two that can legitimately do nothing — and save() re-synchronises the child
    // line rows, so a no-op write would delete and reinsert every line to store
    // identical data.
    // ---------------------------------------------------------------------

    public function testReschedulingToTheSameInstantWritesNothing(): void
    {
        $id = $this->seedScheduled();

        $savesBefore = $this->bookings->saveCount;

        $this->service->reschedule(new RescheduleBooking($id, $this->start()), $this->now());

        $this->assertSame($savesBefore, $this->bookings->saveCount);
        $this->assertSame(0, $this->transaction->started);
    }

    public function testAnUnchangedLineUpWritesNothing(): void
    {
        $id = $this->seedScheduled();

        $savesBefore = $this->bookings->saveCount;

        // The same line the booking was seeded with.
        $this->service->replaceLines(new ReplaceBookingLines($id, [$this->line()]), $this->now());

        $this->assertSame($savesBefore, $this->bookings->saveCount);
        $this->assertSame(0, $this->transaction->started);
    }

    public function testANoOpRescheduleReleasesNoEvent(): void
    {
        // Nothing happened, so nothing may be announced.
        $id = $this->seedScheduled();

        $this->service->reschedule(new RescheduleBooking($id, $this->start()), $this->now());

        $this->assertSame([], $this->bookings->released);
    }

    public function testARealRescheduleStillWrites(): void
    {
        // The guard must not swallow a genuine change.
        $id = $this->seedScheduled();

        $savesBefore = $this->bookings->saveCount;

        $this->service->reschedule(
            new RescheduleBooking($id, new DateTimeImmutable('2026-08-02 14:00:00', new DateTimeZone('UTC'))),
            $this->now()
        );

        $this->assertSame($savesBefore + 1, $this->bookings->saveCount);
        $this->assertSame(1, $this->transaction->committed);
    }

    public function testARealLineChangeStillWrites(): void
    {
        $id = $this->seedScheduled();

        $savesBefore = $this->bookings->saveCount;

        $this->service->replaceLines(
            new ReplaceBookingLines($id, [$this->line(minorUnits: 9999)]),
            $this->now()
        );

        $this->assertSame($savesBefore + 1, $this->bookings->saveCount);
    }

    // ---------------------------------------------------------------------
    // Reading
    //
    // The read API exists so the admin screens never hold a repository. What is
    // asserted is that it delegates, scopes and filters; how rows are fetched
    // belongs to the repository's own integration suite.
    // ---------------------------------------------------------------------

    public function testBookingsAreListedForTheBranchThatWasAsked(): void
    {
        $this->seedScheduled();
        $this->seedAt(self::OTHER_BRANCH, 501);

        $listed = $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));

        $this->assertCount(1, $listed->items);
        $this->assertSame('BK-000500', $listed->items[0]->reference()->value);
    }

    public function testCancelledBookingsAreListedToo(): void
    {
        // They are the branch's record of what did not happen; hiding them would
        // misreport the day.
        $id = $this->seedScheduled();
        $this->service->cancel(new CancelBooking($id), $this->now());

        $listed = $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));

        $this->assertCount(1, $listed->items);
        $this->assertSame(BookingStatus::Cancelled, $listed->items[0]->status());
    }

    public function testScheduledBetweenFiltersOnTheWindowStart(): void
    {
        $this->seedScheduled();

        $inRange = $this->service->scheduledBetween(
            BranchId::fromInt(self::BRANCH),
            [],
            DateRange::between(
                new DateTimeImmutable('2026-08-01 00:00:00', new DateTimeZone('UTC')),
                new DateTimeImmutable('2026-08-01 23:59:59', new DateTimeZone('UTC'))
            ),
            Pagination::of(20)
        );

        $this->assertCount(1, $inRange->items);
    }

    public function testScheduledBetweenExcludesWhatFallsOutsideTheRange(): void
    {
        $this->seedScheduled();

        $outOfRange = $this->service->scheduledBetween(
            BranchId::fromInt(self::BRANCH),
            [],
            DateRange::between(
                new DateTimeImmutable('2026-09-01 00:00:00', new DateTimeZone('UTC')),
                new DateTimeImmutable('2026-09-30 23:59:59', new DateTimeZone('UTC'))
            ),
            Pagination::of(20)
        );

        $this->assertCount(0, $outOfRange->items);
    }

    public function testScheduledBetweenFiltersByStatus(): void
    {
        $id = $this->seedScheduled();
        $this->service->start(new StartBooking($id), $this->now());

        $range = DateRange::between(
            new DateTimeImmutable('2026-08-01 00:00:00', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-08-01 23:59:59', new DateTimeZone('UTC'))
        );

        $this->assertCount(
            1,
            $this->service->scheduledBetween(
                BranchId::fromInt(self::BRANCH),
                [BookingStatus::InProgress],
                $range,
                Pagination::of(20)
            )->items
        );

        $this->assertCount(
            0,
            $this->service->scheduledBetween(
                BranchId::fromInt(self::BRANCH),
                [BookingStatus::Scheduled],
                $range,
                Pagination::of(20)
            )->items
        );
    }

    public function testAnEmptyStatusListMeansAnyStatus(): void
    {
        // The filter is absent, not empty.
        $id = $this->seedScheduled();
        $this->service->cancel(new CancelBooking($id), $this->now());

        $found = $this->service->scheduledBetween(
            BranchId::fromInt(self::BRANCH),
            [],
            DateRange::between(
                new DateTimeImmutable('2026-08-01 00:00:00', new DateTimeZone('UTC')),
                new DateTimeImmutable('2026-08-01 23:59:59', new DateTimeZone('UTC'))
            ),
            Pagination::of(20)
        );

        $this->assertCount(1, $found->items);
    }

    public function testABookingIsFoundByItsReference(): void
    {
        $this->seedScheduled();

        $found = $this->service->findByReference(
            BranchId::fromInt(self::BRANCH),
            BookingReference::fromString('BK-000500')
        );

        $this->assertNotNull($found);
        $this->assertSame(500, $found->requireId()->toInt());
    }

    public function testAnUnknownReferenceYieldsNull(): void
    {
        // Null rather than an exception: an operator mistyping a reference is a
        // miss, not a fault.
        $this->assertNull(
            $this->service->findByReference(
                BranchId::fromInt(self::BRANCH),
                BookingReference::fromString('BK-999999')
            )
        );
    }

    public function testAReferenceLookupIsScopedToItsBranch(): void
    {
        // References are numbered per branch, so the same one may exist at two.
        $this->seedScheduled();

        $this->assertNull(
            $this->service->findByReference(
                BranchId::fromInt(self::OTHER_BRANCH),
                BookingReference::fromString('BK-000500')
            )
        );
    }

    public function testACustomersHistoryIsListed(): void
    {
        $this->seedScheduled();

        $history = $this->service->listForCustomer(
            BranchId::fromInt(self::BRANCH),
            CustomerId::fromInt(self::CUSTOMER),
            Pagination::of(20)
        );

        $this->assertCount(1, $history->items);
    }

    public function testAnotherCustomersHistoryIsNotReturned(): void
    {
        $this->seedScheduled();

        $history = $this->service->listForCustomer(
            BranchId::fromInt(self::BRANCH),
            CustomerId::fromInt(self::CUSTOMER + 99),
            Pagination::of(20)
        );

        $this->assertCount(0, $history->items);
    }

    public function testAVehiclesHistoryIsListed(): void
    {
        $this->seedScheduled();

        $history = $this->service->listForVehicle(
            BranchId::fromInt(self::BRANCH),
            VehicleId::fromInt(self::VEHICLE),
            Pagination::of(20)
        );

        $this->assertCount(1, $history->items);
    }

    public function testGetLoadsASingleBooking(): void
    {
        $id = $this->seedScheduled();

        $this->assertSame('BK-000500', $this->service->get($id)->reference()->value);
    }

    public function testGetRefusesAnIdentifierThatDoesNotExist(): void
    {
        $this->expectException(BookingNotFoundException::class);

        $this->service->get(BookingId::fromInt(404));
    }

    public function testReadingOpensNoTransaction(): void
    {
        // A read is not a write boundary; opening one would be a round trip
        // bought for nothing.
        $this->seedScheduled();

        $before = $this->transaction->started;

        $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));
        $this->service->listForCustomer(
            BranchId::fromInt(self::BRANCH),
            CustomerId::fromInt(self::CUSTOMER),
            Pagination::of(20)
        );
        $this->service->findByReference(
            BranchId::fromInt(self::BRANCH),
            BookingReference::fromString('BK-000500')
        );

        $this->assertSame($before, $this->transaction->started);
    }

    public function testTheServiceExposesNoFreeTextSearch(): void
    {
        // A booking has no name to search; its lookup key is the reference, and
        // findByReference() answers that exactly. A LIKE scan would need a joined
        // read model the repository does not offer.
        $this->assertFalse(method_exists(BookingService::class, 'search'));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW, new DateTimeZone('UTC'));
    }

    private function start(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::START, new DateTimeZone('UTC'));
    }

    private function line(
        int $serviceId = 1,
        int $minorUnits = 5000,
        int $duration = 30,
        int $quantity = 1,
        string $currency = 'SAR',
    ): BookingLine {
        return BookingLine::create(
            serviceId: $serviceId,
            name: 'Exterior Wash',
            unitPrice: Money::fromMinorUnits($minorUnits, Currency::fromCode($currency)),
            durationMinutes: $duration,
            quantity: $quantity,
        );
    }

    /**
     * @param list<BookingLine>|null $lines
     */
    private function registerCommand(
        ?array $lines = null,
        ?DateTimeImmutable $start = null,
        int $customerId = self::CUSTOMER,
        int $vehicleId = self::VEHICLE,
    ): RegisterBooking {
        return new RegisterBooking(
            customerId: CustomerId::fromInt($customerId),
            vehicleId: VehicleId::fromInt($vehicleId),
            start: $start ?? $this->start(),
            lines: $lines ?? [$this->line()],
        );
    }

    private function branch(int $id): Branch
    {
        $branch = Branch::create(
            slug: Slug::fromString('branch-' . $id),
            name: 'Branch ' . $id,
            timezone: Timezone::fromString('Asia/Riyadh'),
            currency: Currency::fromCode('SAR'),
        );
        $branch->assignId(BranchId::fromInt($id));

        return $branch;
    }

    private function customer(int $id, int $branchId): Customer
    {
        $customer = Customer::create(
            branchId: BranchId::fromInt($branchId),
            name: PersonName::of('Sara', 'Ahmed'),
            phone: PhoneNumber::fromInput('+966500000' . str_pad((string) $id, 3, '0', STR_PAD_LEFT)),
        );
        $customer->assignId(CustomerId::fromInt($id));

        return $customer;
    }

    private function vehicle(int $id, int $branchId, int $customerId): Vehicle
    {
        $vehicle = Vehicle::register(
            branchId: BranchId::fromInt($branchId),
            customerId: CustomerId::fromInt($customerId),
            plate: PlateNumber::fromString('ABC' . $id),
            type: VehicleType::Car,
        );
        $vehicle->assignId(VehicleId::fromInt($id));

        return $vehicle;
    }

    /**
     * A persisted, Scheduled booking already in the repository, with the save
     * counters reset so a test asserts only its own writes.
     */
    private function seedScheduled(): BookingId
    {
        return $this->seedWithStatus(BookingStatus::Scheduled);
    }

    /**
     * A persisted, Scheduled booking at another branch, for scoping assertions.
     */
    private function seedAt(int $branchId, int $bookingId): BookingId
    {
        $booking = Booking::reconstitute(
            id: BookingId::fromInt($bookingId),
            branchId: BranchId::fromInt($branchId),
            customerId: CustomerId::fromInt(self::CUSTOMER),
            vehicleId: VehicleId::fromInt(self::VEHICLE),
            reference: BookingReference::fromString('BK-000' . $bookingId),
            status: BookingStatus::Scheduled,
            start: $this->start(),
            notes: null,
            lines: [$this->line()],
            createdAt: $this->now(),
            updatedAt: $this->now(),
        );

        $this->bookings->seed($booking);

        return $booking->requireId();
    }

    private function seedWithStatus(BookingStatus $status): BookingId
    {
        $booking = Booking::reconstitute(
            id: BookingId::fromInt(500),
            branchId: BranchId::fromInt(self::BRANCH),
            customerId: CustomerId::fromInt(self::CUSTOMER),
            vehicleId: VehicleId::fromInt(self::VEHICLE),
            reference: BookingReference::fromString('BK-000500'),
            status: $status,
            start: $this->start(),
            notes: null,
            lines: [$this->line()],
            createdAt: $this->now(),
            updatedAt: $this->now(),
        );

        $this->bookings->seed($booking);

        return $booking->requireId();
    }
}
