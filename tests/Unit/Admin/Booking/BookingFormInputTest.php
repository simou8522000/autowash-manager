<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Admin\Booking;

use AutoWashManager\Admin\Booking\BookingFormInput;
use AutoWashManager\Application\Booking\Command\CancelBooking;
use AutoWashManager\Application\Booking\Command\CompleteBooking;
use AutoWashManager\Application\Booking\Command\MarkBookingNoShow;
use AutoWashManager\Application\Booking\Command\StartBooking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Shared\Timezone;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * The booking form's validation behaviour, tested with WordPress unloaded.
 *
 * THE TIMEZONE ASSERTIONS CARRY MOST OF THE WEIGHT. This class owns the single
 * conversion between what an operator types — local time at their branch — and
 * what the Application layer stores, which is UTC. Getting it wrong does not
 * throw; it silently books the wrong hour, which is the most expensive quiet bug
 * available in this product.
 *
 * The lifecycle assertions matter for a different reason: legality is read from
 * BookingStatus, so these tests prove the form consults the aggregate's table
 * rather than carrying a copy that could drift.
 *
 * @covers \AutoWashManager\Admin\Booking\BookingFormInput
 */
final class BookingFormInputTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    public function testAValidSubmissionYieldsEveryPartOfTheRequest(): void
    {
        $form = BookingFormInput::forCreate($this->riyadh(), $this->validInput(), ['7' => '2']);

        $this->assertTrue($form->isValid());
        $this->assertSame(10, $form->customerId()->toInt());
        $this->assertSame(20, $form->vehicleId()->toInt());
        $this->assertCount(1, $form->requestedServices());
        $this->assertSame(7, $form->requestedServices()[0]->serviceId->toInt());
        $this->assertSame(2, $form->requestedServices()[0]->quantity);
    }

    public function testNotesAreCarriedAndOptional(): void
    {
        $withNotes = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(['notes' => 'Leave the keys at reception.']),
            ['7' => '1']
        );

        $this->assertSame('Leave the keys at reception.', $withNotes->notes());

        $without = BookingFormInput::forCreate($this->riyadh(), $this->validInput(), ['7' => '1']);

        $this->assertNull($without->notes());
    }

    public function testAnInvalidSubmissionRefusesToHandOverAnything(): void
    {
        $this->expectException(LogicException::class);

        BookingFormInput::forCreate($this->riyadh(), [], [])->customerId();
    }

    public function testEveryProblemIsReportedAtOnce(): void
    {
        $form = BookingFormInput::forCreate($this->riyadh(), [
            'customer_id' => '',
            'vehicle_id'  => '',
            'date'        => '',
            'time'        => '',
        ], []);

        // customer, vehicle, date, time, services
        $this->assertCount(5, $form->errors());
    }

    // ---------------------------------------------------------------------
    // Timezone conversion
    // ---------------------------------------------------------------------

    public function testALocalTimeIsConvertedToUtc(): void
    {
        // 09:00 in Asia/Riyadh (UTC+3) is 06:00 UTC.
        $form = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(['date' => '2026-08-01', 'time' => '09:00']),
            ['7' => '1']
        );

        $this->assertSame('2026-08-01T06:00:00+00:00', $form->startUtc()->format(DATE_ATOM));
    }

    public function testTheConvertedInstantIsActuallyInUtc(): void
    {
        $form = BookingFormInput::forCreate($this->riyadh(), $this->validInput(), ['7' => '1']);

        $this->assertSame('UTC', $form->startUtc()->getTimezone()->getName());
    }

    public function testADifferentBranchTimezoneGivesADifferentInstant(): void
    {
        // The same wall-clock time at two branches is two different moments.
        $riyadh = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(['time' => '09:00']),
            ['7' => '1']
        );

        $london = BookingFormInput::forCreate(
            Timezone::fromString('Europe/London'),
            $this->validInput(['time' => '09:00']),
            ['7' => '1']
        );

        $this->assertNotSame(
            $riyadh->startUtc()->format(DATE_ATOM),
            $london->startUtc()->format(DATE_ATOM)
        );
    }

    public function testAUtcBranchNeedsNoShift(): void
    {
        $form = BookingFormInput::forCreate(
            Timezone::utc(),
            $this->validInput(['date' => '2026-08-01', 'time' => '09:00']),
            ['7' => '1']
        );

        $this->assertSame('2026-08-01T09:00:00+00:00', $form->startUtc()->format(DATE_ATOM));
    }

    public function testAMidnightLocalTimeCrossesTheDateCorrectly(): void
    {
        // 00:30 in Riyadh is the previous day at 21:30 UTC — the case a naive
        // string concatenation gets wrong.
        $form = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(['date' => '2026-08-01', 'time' => '00:30']),
            ['7' => '1']
        );

        $this->assertSame('2026-07-31T21:30:00+00:00', $form->startUtc()->format(DATE_ATOM));
    }

    // ---------------------------------------------------------------------
    // Invalid dates and times
    // ---------------------------------------------------------------------

    public function testAMissingDateIsReported(): void
    {
        $form = BookingFormInput::forCreate($this->riyadh(), $this->validInput(['date' => '']), ['7' => '1']);

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('date', $form->errors());
    }

    public function testAMissingTimeIsReported(): void
    {
        $form = BookingFormInput::forCreate($this->riyadh(), $this->validInput(['time' => '']), ['7' => '1']);

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('time', $form->errors());
    }

    public function testAMalformedDateIsRefused(): void
    {
        foreach (['01-08-2026', '2026/08/01', 'next tuesday', '2026-8-1'] as $bad) {
            $form = BookingFormInput::forCreate(
                $this->riyadh(),
                $this->validInput(['date' => $bad]),
                ['7' => '1']
            );

            $this->assertFalse($form->isValid(), sprintf('"%s" must be refused.', $bad));
            $this->assertArrayHasKey('date', $form->errors());
        }
    }

    public function testAMalformedTimeIsRefused(): void
    {
        foreach (['9am', '25:00:00', '9:00', 'noon'] as $bad) {
            $form = BookingFormInput::forCreate(
                $this->riyadh(),
                $this->validInput(['time' => $bad]),
                ['7' => '1']
            );

            $this->assertFalse($form->isValid(), sprintf('"%s" must be refused.', $bad));
        }
    }

    public function testAnImpossibleDateIsRefusedRatherThanRolledOver(): void
    {
        // PHP would silently turn 2026-02-30 into 2026-03-02. A booking on a day
        // that does not exist must be an error, not a surprise.
        $form = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(['date' => '2026-02-30']),
            ['7' => '1']
        );

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('date', $form->errors());
    }

    public function testAnImpossibleTimeIsRefused(): void
    {
        $form = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(['time' => '99:99']),
            ['7' => '1']
        );

        $this->assertFalse($form->isValid());
    }

    public function testWhetherTheStartIsInThePastIsLeftToTheApplicationLayer(): void
    {
        // The form only insists the instant is real. The past-date rule needs a
        // clock, and BookingService owns it — duplicating it here would create a
        // second copy that could drift.
        $form = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(['date' => '1999-01-01']),
            ['7' => '1']
        );

        $this->assertTrue($form->isValid());
    }

    // ---------------------------------------------------------------------
    // Customer and vehicle
    // ---------------------------------------------------------------------

    public function testAMissingCustomerIsReported(): void
    {
        $form = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(['customer_id' => '']),
            ['7' => '1']
        );

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('customer_id', $form->errors());
    }

    public function testAMissingVehicleIsReported(): void
    {
        $form = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(['vehicle_id' => '']),
            ['7' => '1']
        );

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('vehicle_id', $form->errors());
    }

    public function testUnusableIdentifiersAreReported(): void
    {
        foreach (['0', '-3', 'ten'] as $bad) {
            $form = BookingFormInput::forCreate(
                $this->riyadh(),
                $this->validInput(['customer_id' => $bad]),
                ['7' => '1']
            );

            $this->assertFalse($form->isValid(), sprintf('"%s" must be refused.', $bad));
            $this->assertArrayHasKey('customer_id', $form->errors());
        }
    }

    public function testWhetherTheVehicleBelongsToTheCustomerIsNotDecidedHere(): void
    {
        // That rule needs both aggregates and lives in BookingService. The form
        // cannot see either, so it must pass a pair it has no reason to reject.
        $form = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(['customer_id' => '10', 'vehicle_id' => '999']),
            ['7' => '1']
        );

        $this->assertTrue($form->isValid());
    }

    // ---------------------------------------------------------------------
    // Services and quantities
    // ---------------------------------------------------------------------

    public function testQuantitiesBecomeRequestedServices(): void
    {
        $form = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(),
            ['7' => '2', '9' => '1']
        );

        $this->assertCount(2, $form->requestedServices());
        $this->assertSame([7, 9], array_map(
            static fn ($r): int => $r->serviceId->toInt(),
            $form->requestedServices()
        ));
    }

    public function testAZeroQuantityMeansNotChosen(): void
    {
        // One control both adds and removes a service.
        $form = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(),
            ['7' => '1', '9' => '0']
        );

        $this->assertCount(1, $form->requestedServices());
        $this->assertSame(7, $form->requestedServices()[0]->serviceId->toInt());
    }

    public function testAnEmptyQuantityMeansNotChosen(): void
    {
        $form = BookingFormInput::forCreate($this->riyadh(), $this->validInput(), ['7' => '1', '9' => '']);

        $this->assertCount(1, $form->requestedServices());
    }

    public function testChoosingNothingIsReported(): void
    {
        $form = BookingFormInput::forCreate($this->riyadh(), $this->validInput(), ['7' => '0']);

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('services', $form->errors());
    }

    public function testANonNumericQuantityIsReported(): void
    {
        foreach (['two', '1.5', '-2'] as $bad) {
            $form = BookingFormInput::forCreate($this->riyadh(), $this->validInput(), ['7' => $bad]);

            $this->assertFalse($form->isValid(), sprintf('"%s" must be refused.', $bad));
            $this->assertArrayHasKey('services', $form->errors());
        }
    }

    public function testUnusableServiceIdentifiersAreDropped(): void
    {
        $form = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(),
            ['0' => '1', '-4' => '2', '7' => '1']
        );

        $this->assertCount(1, $form->requestedServices());
        $this->assertSame(7, $form->requestedServices()[0]->serviceId->toInt());
    }

    public function testTheOrderTheServicesArrivedInIsPreserved(): void
    {
        // The submitted sequence becomes the persisted line order.
        $form = BookingFormInput::forCreate(
            $this->riyadh(),
            $this->validInput(),
            ['9' => '1', '3' => '1', '7' => '1']
        );

        $this->assertSame([9, 3, 7], array_map(
            static fn ($r): int => $r->serviceId->toInt(),
            $form->requestedServices()
        ));
    }

    // ---------------------------------------------------------------------
    // Replace lines
    // ---------------------------------------------------------------------

    public function testForLinesYieldsOnlyTheRequestedServices(): void
    {
        $form = BookingFormInput::forLines(['7' => '3']);

        $this->assertTrue($form->isValid());
        $this->assertCount(1, $form->requestedServices());
        $this->assertSame(3, $form->requestedServices()[0]->quantity);
    }

    public function testForLinesRefusesAnEmptyLineUp(): void
    {
        // A booking needs at least one line; the aggregate says so, and the form
        // reports it early with a clearer message.
        $form = BookingFormInput::forLines([]);

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('services', $form->errors());
    }

    // ---------------------------------------------------------------------
    // Reschedule
    // ---------------------------------------------------------------------

    public function testAValidRescheduleProducesTheCommandInUtc(): void
    {
        $form = BookingFormInput::forReschedule(
            $this->riyadh(),
            ['date' => '2026-08-02', 'time' => '14:00']
        );

        $this->assertTrue($form->isValid());

        $command = $form->rescheduleCommand(BookingId::fromInt(500));

        $this->assertSame(500, $command->bookingId->toInt());
        $this->assertSame('2026-08-02T11:00:00+00:00', $command->newStart->format(DATE_ATOM));
    }

    public function testARescheduleWithNoDateIsRefused(): void
    {
        $form = BookingFormInput::forReschedule($this->riyadh(), ['time' => '14:00']);

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('date', $form->errors());
    }

    public function testAnInvalidRescheduleRefusesToHandOverACommand(): void
    {
        $this->expectException(LogicException::class);

        BookingFormInput::forReschedule($this->riyadh(), [])->rescheduleCommand(BookingId::fromInt(500));
    }

    public function testARescheduleAsksForNoServices(): void
    {
        // Structural: moving a booking does not touch its line-up.
        $form = BookingFormInput::forReschedule(
            $this->riyadh(),
            ['date' => '2026-08-02', 'time' => '14:00']
        );

        $this->assertSame([], $form->requestedServices());
    }

    // ---------------------------------------------------------------------
    // Lifecycle commands
    // ---------------------------------------------------------------------

    public function testEachLegalTransitionProducesItsCommand(): void
    {
        $id = BookingId::fromInt(500);

        $this->assertInstanceOf(
            StartBooking::class,
            BookingFormInput::statusCommand($id, BookingStatus::Scheduled, 'start')
        );
        $this->assertInstanceOf(
            CancelBooking::class,
            BookingFormInput::statusCommand($id, BookingStatus::Scheduled, 'cancel')
        );
        $this->assertInstanceOf(
            MarkBookingNoShow::class,
            BookingFormInput::statusCommand($id, BookingStatus::Scheduled, 'no_show')
        );
        $this->assertInstanceOf(
            CompleteBooking::class,
            BookingFormInput::statusCommand($id, BookingStatus::InProgress, 'complete')
        );
        $this->assertInstanceOf(
            CancelBooking::class,
            BookingFormInput::statusCommand($id, BookingStatus::InProgress, 'cancel')
        );
    }

    public function testAnIllegalTransitionProducesNoCommand(): void
    {
        $id = BookingId::fromInt(500);

        // Completing something not yet started, and starting something already
        // in progress.
        $this->assertNull(BookingFormInput::statusCommand($id, BookingStatus::Scheduled, 'complete'));
        $this->assertNull(BookingFormInput::statusCommand($id, BookingStatus::InProgress, 'start'));
        $this->assertNull(BookingFormInput::statusCommand($id, BookingStatus::InProgress, 'no_show'));
    }

    public function testTerminalStatusesAllowNothing(): void
    {
        $id = BookingId::fromInt(500);

        foreach ([BookingStatus::Completed, BookingStatus::Cancelled, BookingStatus::NoShow] as $terminal) {
            foreach (['start', 'complete', 'cancel', 'no_show'] as $action) {
                $this->assertNull(
                    BookingFormInput::statusCommand($id, $terminal, $action),
                    sprintf('%s must not allow %s.', $terminal->value, $action)
                );
            }
        }
    }

    public function testAnUnknownActionFailsSafely(): void
    {
        // It must not fall through to a default that would cancel a booking
        // somebody meant to start.
        foreach (['', 'delete', 'nonsense', 'START'] as $action) {
            $this->assertNull(
                BookingFormInput::statusCommand(BookingId::fromInt(500), BookingStatus::Scheduled, $action)
            );
        }
    }

    public function testLegalityMatchesTheAggregatesOwnTable(): void
    {
        // The form must not carry its own copy of the transition table. For every
        // status and every action, a command exists exactly when the enum says the
        // transition is allowed.
        foreach (BookingStatus::cases() as $current) {
            foreach (['start', 'complete', 'cancel', 'no_show'] as $action) {
                $target  = BookingFormInput::targetStatus($action);
                $command = BookingFormInput::statusCommand(BookingId::fromInt(500), $current, $action);

                $this->assertSame(
                    null !== $target && $current->canTransitionTo($target),
                    null !== $command,
                    sprintf('%s + %s disagreed with BookingStatus.', $current->value, $action)
                );
            }
        }
    }

    public function testActionForIsTheInverseOfTargetStatus(): void
    {
        // The view renders one button per legal transition using actionFor(); if
        // the two ever disagreed, a button would post an action nothing accepts.
        foreach (
            [
                BookingStatus::InProgress,
                BookingStatus::Completed,
                BookingStatus::Cancelled,
                BookingStatus::NoShow,
            ] as $target
        ) {
            $action = BookingFormInput::actionFor($target);

            $this->assertNotNull($action);
            $this->assertSame($target, BookingFormInput::targetStatus($action));
        }
    }

    public function testScheduledIsNotReachableAsAnAction(): void
    {
        // Nothing transitions INTO Scheduled — a booking starts there. Rescheduling
        // is a separate action with its own command.
        $this->assertNull(BookingFormInput::actionFor(BookingStatus::Scheduled));
    }

    // ---------------------------------------------------------------------
    // Structural
    // ---------------------------------------------------------------------

    public function testTheFormNeverBuildsTheCommandsThatNeedAssembledLines(): void
    {
        // RegisterBooking and ReplaceBookingLines carry BookingLine snapshots, and
        // only BookingLineAssembler may build those — it reads live catalogue
        // prices, which needs a repository this class must never touch.
        foreach (['registerCommand', 'replaceLinesCommand'] as $method) {
            $this->assertFalse(
                method_exists(BookingFormInput::class, $method),
                sprintf('%s() must not exist on the booking form.', $method)
            );
        }
    }

    public function testTheFormPerformsNoReferenceLookup(): void
    {
        // Finding a booking by reference is a read through BookingService, done by
        // the screen. A form that looked records up would need a repository.
        foreach (['findByReference', 'lookup', 'search'] as $method) {
            $this->assertFalse(
                method_exists(BookingFormInput::class, $method),
                sprintf('%s() must not exist on the booking form.', $method)
            );
        }
    }

    public function testTheFormOffersNoDeletionAndNoNotesEdit(): void
    {
        // There is no delete (ADR-018), and notes are immutable in v1.
        foreach (['deleteCommand', 'changeNotesCommand', 'notesCommand'] as $method) {
            $this->assertFalse(
                method_exists(BookingFormInput::class, $method),
                sprintf('%s() must not exist on the booking form.', $method)
            );
        }
    }

    public function testTheCreateRequestCarriesNoBranch(): void
    {
        // A booking takes its branch from its customer; the form never states one.
        $form = BookingFormInput::forCreate($this->riyadh(), $this->validInput(), ['7' => '1']);

        $this->assertFalse(method_exists($form, 'branchId'));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function riyadh(): Timezone
    {
        return Timezone::fromString('Asia/Riyadh');
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function validInput(array $overrides = []): array
    {
        return array_merge([
            'customer_id' => '10',
            'vehicle_id'  => '20',
            'date'        => '2026-08-01',
            'time'        => '09:00',
        ], $overrides);
    }
}
