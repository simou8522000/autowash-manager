<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Booking;

use AutoWashManager\Application\Booking\Command\CancelBooking;
use AutoWashManager\Application\Booking\Command\CompleteBooking;
use AutoWashManager\Application\Booking\Command\MarkBookingNoShow;
use AutoWashManager\Application\Booking\Command\RegisterBooking;
use AutoWashManager\Application\Booking\Command\ReplaceBookingLines;
use AutoWashManager\Application\Booking\Command\RescheduleBooking;
use AutoWashManager\Application\Booking\Command\StartBooking;
use AutoWashManager\Application\Booking\Exception\BookingValidationException;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Booking\BookingReferenceGeneratorInterface;
use AutoWashManager\Domain\Booking\BookingRepositoryInterface;
use AutoWashManager\Domain\Booking\Exception\BookingNotFoundException;
use AutoWashManager\Domain\Booking\Exception\BookingTransitionException;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Application service for the Booking aggregate.
 *
 * ORCHESTRATION ONLY. Every rule the aggregate can enforce with data it already
 * holds stays in the aggregate: at least one line, uniform line currency, the
 * status transition table, recomputing the window and the total. This service
 * adds exactly the three things the aggregate cannot do for itself.
 *
 * 1. CROSS-AGGREGATE VALIDATION. A booking references its branch, customer and
 *    vehicle by id and can never load them. The service does: it derives the
 *    branch from the customer (never from the caller), checks that all three are
 *    active, that the vehicle really belongs to that customer, and that the line
 *    prices are in the branch's currency.
 *
 * 2. THE PAST-DATE RULE. "A booking may not start in the past" needs a clock, and
 *    the Domain is deliberately clock-free — an aggregate that read the system
 *    time would be untestable and would behave differently on every run. So the
 *    rule lives here, applied on creation and on every reschedule.
 *
 * 3. TRANSACTION BOUNDARIES. Every write runs inside transactional(), so the
 *    aggregate's recorded events are buffered by the deferring dispatcher and
 *    released only after the commit (ADR-010). The service never dispatches an
 *    event itself; it only decides where the transaction begins and ends.
 *
 * The reference is not generated here either — that algorithm sits behind
 * BookingReferenceGeneratorInterface, so this service merely asks for one.
 *
 * Depends only on Domain contracts and a Core transaction contract; never on
 * Infrastructure or Database.
 */
final class BookingService
{
    public function __construct(
        private readonly BookingRepositoryInterface $bookings,
        private readonly BranchRepositoryInterface $branches,
        private readonly CustomerRepositoryInterface $customers,
        private readonly VehicleRepositoryInterface $vehicles,
        private readonly BookingReferenceGeneratorInterface $references,
        private readonly TransactionInterface $transactions,
    ) {
    }

    /**
     * Books a wash for a customer's vehicle.
     *
     * The branch is taken from the customer, never from the caller — the same
     * rule VehicleService applies. `$now` is injectable so the past-date rule is
     * testable without touching the system clock.
     *
     * @throws BookingValidationException When a cross-aggregate rule or the
     *                                    past-date rule is violated.
     * @throws InvalidValueException      When the lines are empty or mix currencies.
     */
    public function register(RegisterBooking $command, ?DateTimeImmutable $now = null): BookingId
    {
        $now = $this->now($now);

        $this->assertNotInThePast($command->start, $now);

        $customer = $this->customers->get($command->customerId);
        $branchId = $customer->branchId();
        $branch   = $this->branches->get($branchId);

        if (!$branch->isActive()) {
            throw BookingValidationException::branchInactive($branchId);
        }

        if (!$customer->isActive()) {
            throw BookingValidationException::customerInactive($command->customerId);
        }

        $vehicle = $this->vehicles->get($command->vehicleId);

        if (!$vehicle->customerId()->equals($command->customerId)) {
            throw BookingValidationException::vehicleNotOwnedBy($command->vehicleId, $command->customerId);
        }

        if (!$vehicle->branchId()->equals($branchId)) {
            throw BookingValidationException::vehicleAtDifferentBranch(
                $command->vehicleId,
                $vehicle->branchId(),
                $branchId
            );
        }

        if (!$vehicle->isActive()) {
            throw BookingValidationException::vehicleInactive($command->vehicleId);
        }

        $this->assertLinesPricedInBranchCurrency($command->lines, $branch);

        $booking = Booking::schedule(
            branchId: $branchId,
            customerId: $command->customerId,
            vehicleId: $command->vehicleId,
            reference: $this->references->generate($branchId),
            start: $command->start,
            lines: $command->lines,
            notes: $command->notes,
            now: $now,
        );

        $this->persist($booking);

        return $booking->requireId();
    }

    /**
     * Moves a booking to a new start time.
     *
     * The past-date rule applies here too: a booking may not be rescheduled into
     * the past. Whether the booking is still reschedulable at all (Scheduled only)
     * is the aggregate's decision, not this service's.
     *
     * @throws BookingNotFoundException
     * @throws BookingValidationException  When the new start is in the past.
     * @throws BookingTransitionException  When the booking is no longer Scheduled.
     */
    public function reschedule(RescheduleBooking $command, ?DateTimeImmutable $now = null): void
    {
        $now = $this->now($now);

        $this->assertNotInThePast($command->newStart, $now);

        $booking = $this->bookings->get($command->bookingId);
        $booking->reschedule($command->newStart, $now);

        $this->persist($booking);
    }

    /**
     * Replaces a booking's line-up.
     *
     * No branch lookup is needed: the aggregate refuses lines in a currency other
     * than its own, and that currency was validated against the branch when the
     * booking was created.
     *
     * @throws BookingNotFoundException
     * @throws BookingTransitionException When the booking is no longer Scheduled.
     * @throws InvalidValueException      When the lines are empty, mix currencies,
     *                                    or differ from the booking's currency.
     */
    public function replaceLines(ReplaceBookingLines $command, ?DateTimeImmutable $now = null): void
    {
        $booking = $this->bookings->get($command->bookingId);
        $booking->replaceLines($command->lines, $this->now($now));

        $this->persist($booking);
    }

    /**
     * @throws BookingNotFoundException
     * @throws BookingTransitionException
     */
    public function start(StartBooking $command, ?DateTimeImmutable $now = null): void
    {
        $booking = $this->bookings->get($command->bookingId);
        $booking->start($this->now($now));

        $this->persist($booking);
    }

    /**
     * @throws BookingNotFoundException
     * @throws BookingTransitionException
     */
    public function complete(CompleteBooking $command, ?DateTimeImmutable $now = null): void
    {
        $booking = $this->bookings->get($command->bookingId);
        $booking->complete($this->now($now));

        $this->persist($booking);
    }

    /**
     * @throws BookingNotFoundException
     * @throws BookingTransitionException
     */
    public function cancel(CancelBooking $command, ?DateTimeImmutable $now = null): void
    {
        $booking = $this->bookings->get($command->bookingId);
        $booking->cancel($this->now($now));

        $this->persist($booking);
    }

    /**
     * @throws BookingNotFoundException
     * @throws BookingTransitionException
     */
    public function markNoShow(MarkBookingNoShow $command, ?DateTimeImmutable $now = null): void
    {
        $booking = $this->bookings->get($command->bookingId);
        $booking->markNoShow($this->now($now));

        $this->persist($booking);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Saves inside a transaction so recorded events are released post-commit
     * (ADR-010). The repository dispatches them; this service only bounds the
     * transaction.
     */
    private function persist(Booking $booking): void
    {
        $this->transactions->transactional(function () use ($booking): void {
            $this->bookings->save($booking);
        });
    }

    /**
     * The past-date rule. An instant equal to now is accepted — only a strictly
     * earlier one is "in the past", so booking for this very moment is allowed.
     *
     * @throws BookingValidationException
     */
    private function assertNotInThePast(DateTimeImmutable $start, DateTimeImmutable $now): void
    {
        if ($start < $now) {
            throw BookingValidationException::startInThePast($start, $now);
        }
    }

    /**
     * Every line must be priced in the branch's currency.
     *
     * The aggregate guarantees the lines agree with EACH OTHER; only the service
     * can check they agree with the BRANCH, because the aggregate cannot load it.
     * An empty list passes here and is rejected by the aggregate, which owns the
     * "at least one line" rule.
     *
     * @param list<BookingLine> $lines
     *
     * @throws BookingValidationException
     */
    private function assertLinesPricedInBranchCurrency(array $lines, Branch $branch): void
    {
        $expected = $branch->currency();

        foreach ($lines as $line) {
            if (!$line->currency()->equals($expected)) {
                throw BookingValidationException::lineCurrencyMismatch(
                    $expected->code,
                    $line->currency()->code
                );
            }
        }
    }

    /**
     * The service's single point of contact with the system clock.
     *
     * Application may read the clock; Domain may not. Keeping it in one private
     * method means every use case is time-injectable for tests, and there is
     * exactly one place to swap in a Clock abstraction should one ever be needed.
     */
    private function now(?DateTimeImmutable $now): DateTimeImmutable
    {
        return ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
    }
}
