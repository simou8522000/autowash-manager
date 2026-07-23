<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Booking;

use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Booking\Event\BookingCancelled;
use AutoWashManager\Domain\Booking\Event\BookingCompleted;
use AutoWashManager\Domain\Booking\Event\BookingLinesChanged;
use AutoWashManager\Domain\Booking\Event\BookingNoShow;
use AutoWashManager\Domain\Booking\Event\BookingRescheduled;
use AutoWashManager\Domain\Booking\Event\BookingStarted;
use AutoWashManager\Domain\Booking\Exception\BookingTransitionException;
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
 * The state machine, the Scheduled-only mutations, and their events.
 *
 * @covers \AutoWashManager\Domain\Booking\Booking
 * @covers \AutoWashManager\Domain\Booking\Exception\BookingTransitionException
 */
final class BookingLifecycleTest extends TestCase
{
    private const START = '2026-08-01 09:00:00';

    // ---------------------------------------------------------------------
    // Legal transitions
    // ---------------------------------------------------------------------

    public function testStartMovesAScheduledBookingToInProgress(): void
    {
        $booking = $this->booking(BookingStatus::Scheduled);
        $booking->start();

        $this->assertSame(BookingStatus::InProgress, $booking->status());
        $this->assertInstanceOf(BookingStarted::class, $this->singleEvent($booking));
    }

    public function testCompleteMovesAnInProgressBookingToCompleted(): void
    {
        $booking = $this->booking(BookingStatus::InProgress);
        $booking->complete();

        $this->assertSame(BookingStatus::Completed, $booking->status());
        $this->assertInstanceOf(BookingCompleted::class, $this->singleEvent($booking));
    }

    public function testMarkNoShowMovesAScheduledBookingToNoShow(): void
    {
        $booking = $this->booking(BookingStatus::Scheduled);
        $booking->markNoShow();

        $this->assertSame(BookingStatus::NoShow, $booking->status());
        $this->assertInstanceOf(BookingNoShow::class, $this->singleEvent($booking));
    }

    public function testATransitionAdvancesUpdatedAt(): void
    {
        $booking = $this->booking(BookingStatus::Scheduled);
        $before  = $booking->updatedAt();

        $booking->start(new DateTimeImmutable('2026-08-01 09:05:00', new DateTimeZone('UTC')));

        $this->assertGreaterThan($before->getTimestamp(), $booking->updatedAt()->getTimestamp());
    }

    // ---------------------------------------------------------------------
    // Cancellation — from BOTH Scheduled and InProgress
    // ---------------------------------------------------------------------

    public function testCancelIsLegalFromScheduled(): void
    {
        $booking = $this->booking(BookingStatus::Scheduled);
        $booking->cancel();

        $this->assertSame(BookingStatus::Cancelled, $booking->status());
    }

    public function testCancelIsLegalFromInProgress(): void
    {
        $booking = $this->booking(BookingStatus::InProgress);
        $booking->cancel();

        $this->assertSame(BookingStatus::Cancelled, $booking->status());
    }

    public function testCancellingFromScheduledReportsThePreviousStatus(): void
    {
        $booking = $this->booking(BookingStatus::Scheduled);
        $booking->cancel();

        $event = $this->singleEvent($booking);

        $this->assertInstanceOf(BookingCancelled::class, $event);
        $this->assertSame('scheduled', $event->previousStatus);
    }

    public function testCancellingFromInProgressReportsThePreviousStatus(): void
    {
        $booking = $this->booking(BookingStatus::InProgress);
        $booking->cancel();

        $event = $this->singleEvent($booking);

        $this->assertInstanceOf(BookingCancelled::class, $event);
        $this->assertSame(
            'in_progress',
            $event->previousStatus,
            'Abandoning a started wash must be distinguishable from cancelling before it began.'
        );
    }

    // ---------------------------------------------------------------------
    // Illegal transitions
    // ---------------------------------------------------------------------

    public function testCompletingAScheduledBookingIsRejected(): void
    {
        $this->expectException(BookingTransitionException::class);
        $this->expectExceptionMessage('from "scheduled" to "completed"');

        $this->booking(BookingStatus::Scheduled)->complete();
    }

    public function testStartingAnAlreadyStartedBookingIsRejected(): void
    {
        $this->expectException(BookingTransitionException::class);

        $this->booking(BookingStatus::InProgress)->start();
    }

    public function testMarkingAnInProgressBookingAsNoShowIsRejected(): void
    {
        $this->expectException(BookingTransitionException::class);

        $this->booking(BookingStatus::InProgress)->markNoShow();
    }

    public function testNoTransitionLeavesATerminalStatus(): void
    {
        foreach ([BookingStatus::Completed, BookingStatus::Cancelled, BookingStatus::NoShow] as $terminal) {
            foreach (['start', 'complete', 'cancel', 'markNoShow'] as $action) {
                $booking = $this->booking($terminal);

                try {
                    $this->invoke($booking, $action);
                    self::fail(sprintf('%s() must be refused when %s.', $action, $terminal->value));
                } catch (BookingTransitionException $e) {
                    $this->assertStringContainsString('terminal state', $e->getMessage());
                }
            }
        }
    }

    public function testAnIllegalTransitionRecordsNoEventAndLeavesTheStatusUnchanged(): void
    {
        $booking = $this->booking(BookingStatus::Scheduled);

        try {
            $booking->complete();
        } catch (BookingTransitionException) {
            // expected
        }

        $this->assertSame(BookingStatus::Scheduled, $booking->status());
        $this->assertFalse($booking->hasRecordedEvents());
    }

    // ---------------------------------------------------------------------
    // reschedule()
    // ---------------------------------------------------------------------

    public function testRescheduleMovesTheWindowAndKeepsTheDuration(): void
    {
        $booking  = $this->booking(BookingStatus::Scheduled);
        $duration = $booking->durationInMinutes();

        $booking->reschedule(new DateTimeImmutable('2026-08-02 14:00:00', new DateTimeZone('UTC')));

        $this->assertSame('2026-08-02T14:00:00+00:00', $booking->window()->start->format(DATE_ATOM));
        $this->assertSame($duration, $booking->durationInMinutes());
    }

    public function testRescheduleRecordsTheOldAndNewStart(): void
    {
        $booking = $this->booking(BookingStatus::Scheduled);
        $booking->reschedule(new DateTimeImmutable('2026-08-02 14:00:00', new DateTimeZone('UTC')));

        $event = $this->singleEvent($booking);

        $this->assertInstanceOf(BookingRescheduled::class, $event);
        $this->assertSame('2026-08-01T09:00:00+00:00', $event->previousStartUtc);
        $this->assertSame('2026-08-02T14:00:00+00:00', $event->newStartUtc);
    }

    public function testReschedulingToTheSameInstantIsANoOp(): void
    {
        $booking = $this->booking(BookingStatus::Scheduled);
        $before  = $booking->updatedAt();

        // The same instant expressed in another timezone must still count as
        // unchanged: 12:00 in Riyadh is 09:00 UTC.
        $booking->reschedule(new DateTimeImmutable('2026-08-01 12:00:00', new DateTimeZone('Asia/Riyadh')));

        $this->assertFalse($booking->hasRecordedEvents());
        $this->assertSame($before->getTimestamp(), $booking->updatedAt()->getTimestamp());
    }

    public function testReschedulingAnInProgressBookingIsRejected(): void
    {
        $this->expectException(BookingTransitionException::class);
        $this->expectExceptionMessage('only permitted while it is "scheduled"');

        $this->booking(BookingStatus::InProgress)
            ->reschedule(new DateTimeImmutable('2026-08-02 14:00:00', new DateTimeZone('UTC')));
    }

    public function testReschedulingACompletedBookingIsRejected(): void
    {
        $this->expectException(BookingTransitionException::class);

        $this->booking(BookingStatus::Completed)
            ->reschedule(new DateTimeImmutable('2026-08-02 14:00:00', new DateTimeZone('UTC')));
    }

    // ---------------------------------------------------------------------
    // replaceLines()
    // ---------------------------------------------------------------------

    public function testReplacingLinesRecomputesTheTotal(): void
    {
        $booking = $this->booking(BookingStatus::Scheduled);

        $booking->replaceLines([
            $this->line(minorUnits: 2000, duration: 10, quantity: 2),
        ]);

        $this->assertSame(4000, $booking->total()->minorUnits);
    }

    public function testReplacingLinesRecomputesTheWindowEndButKeepsTheStart(): void
    {
        $booking = $this->booking(BookingStatus::Scheduled);

        $booking->replaceLines([
            $this->line(duration: 45, quantity: 2),
        ]);

        $this->assertSame('2026-08-01T09:00:00+00:00', $booking->window()->start->format(DATE_ATOM));
        $this->assertSame(90, $booking->durationInMinutes());
        $this->assertSame('2026-08-01T10:30:00+00:00', $booking->window()->end->format(DATE_ATOM));
    }

    public function testReplacingLinesRecordsBookingLinesChanged(): void
    {
        $booking = $this->booking(BookingStatus::Scheduled);
        $booking->replaceLines([$this->line(minorUnits: 999)]);

        $this->assertInstanceOf(BookingLinesChanged::class, $this->singleEvent($booking));
    }

    public function testReplacingWithAnIdenticalLineUpIsANoOp(): void
    {
        $booking = $this->booking(BookingStatus::Scheduled);
        $before  = $booking->updatedAt();

        $booking->replaceLines([$this->line()]);

        $this->assertFalse($booking->hasRecordedEvents());
        $this->assertSame($before->getTimestamp(), $booking->updatedAt()->getTimestamp());
    }

    public function testReplacingWithAnEmptyLineUpIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('at least one line');

        $this->booking(BookingStatus::Scheduled)->replaceLines([]);
    }

    public function testReplacementLinesMixingCurrenciesAreRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->booking(BookingStatus::Scheduled)->replaceLines([
            $this->line(currency: 'SAR'),
            $this->line(serviceId: 2, currency: 'USD'),
        ]);
    }

    public function testReplacementLinesInADifferentCurrencyFromTheBookingAreRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('different currencies');

        $this->booking(BookingStatus::Scheduled)->replaceLines([
            $this->line(currency: 'USD'),
        ]);
    }

    public function testReplacingLinesOnAnInProgressBookingIsRejected(): void
    {
        $this->expectException(BookingTransitionException::class);
        $this->expectExceptionMessage('change the lines of');

        $this->booking(BookingStatus::InProgress)->replaceLines([$this->line(minorUnits: 1)]);
    }

    public function testReplacingLinesOnACancelledBookingIsRejected(): void
    {
        $this->expectException(BookingTransitionException::class);

        $this->booking(BookingStatus::Cancelled)->replaceLines([$this->line(minorUnits: 1)]);
    }

    // ---------------------------------------------------------------------
    // Events carry identity once persisted
    // ---------------------------------------------------------------------

    public function testTransitionEventsCarryTheBookingAndBranchIds(): void
    {
        $booking = $this->booking(BookingStatus::Scheduled);
        $booking->start();

        $event = $this->singleEvent($booking);

        $this->assertInstanceOf(BookingStarted::class, $event);
        $this->assertSame(9, $event->bookingId);
        $this->assertSame(1, $event->branchId);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function invoke(Booking $booking, string $action): void
    {
        match ($action) {
            'start'      => $booking->start(),
            'complete'   => $booking->complete(),
            'cancel'     => $booking->cancel(),
            'markNoShow' => $booking->markNoShow(),
            default      => self::fail('Unknown action ' . $action),
        };
    }

    private function singleEvent(Booking $booking): object
    {
        $events = $booking->releaseEvents();

        $this->assertCount(1, $events);

        return $events[0];
    }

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
     * A persisted booking in the requested status, so transition tests start
     * from a realistic state without walking the whole machine each time.
     */
    private function booking(BookingStatus $status): Booking
    {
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
            lines: [$this->line()],
            createdAt: $moment,
            updatedAt: $moment,
        );
    }
}
