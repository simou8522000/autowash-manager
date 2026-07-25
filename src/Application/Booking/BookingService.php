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
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingReferenceGeneratorInterface;
use AutoWashManager\Domain\Booking\BookingRepositoryInterface;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Booking\Exception\BookingNotFoundException;
use AutoWashManager\Domain\Booking\Exception\BookingTransitionException;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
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

        $this->persistIfChanged($booking);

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

        $this->persistIfChanged($booking);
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

        $this->persistIfChanged($booking);
    }

    /**
     * @throws BookingNotFoundException
     * @throws BookingTransitionException
     */
    public function start(StartBooking $command, ?DateTimeImmutable $now = null): void
    {
        $booking = $this->bookings->get($command->bookingId);
        $booking->start($this->now($now));

        $this->persistIfChanged($booking);
    }

    /**
     * @throws BookingNotFoundException
     * @throws BookingTransitionException
     */
    public function complete(CompleteBooking $command, ?DateTimeImmutable $now = null): void
    {
        $booking = $this->bookings->get($command->bookingId);
        $booking->complete($this->now($now));

        $this->persistIfChanged($booking);
    }

    /**
     * @throws BookingNotFoundException
     * @throws BookingTransitionException
     */
    public function cancel(CancelBooking $command, ?DateTimeImmutable $now = null): void
    {
        $booking = $this->bookings->get($command->bookingId);
        $booking->cancel($this->now($now));

        $this->persistIfChanged($booking);
    }

    /**
     * @throws BookingNotFoundException
     * @throws BookingTransitionException
     */
    public function markNoShow(MarkBookingNoShow $command, ?DateTimeImmutable $now = null): void
    {
        $booking = $this->bookings->get($command->bookingId);
        $booking->markNoShow($this->now($now));

        $this->persistIfChanged($booking);
    }

    // -----------------------------------------------------------------------
    // Reading
    //
    // Thin, and deliberately present. The admin screens need to list, filter and
    // load bookings, and a controller holding a repository in order to read would
    // also be able to write with it. One collaborator, one direction — the same
    // reasoning as every other application service in the project.
    //
    // SIX METHODS, WHICH IS THE MOST IN THE PROJECT, because a booking is asked
    // about along more axes than anything else: the whole branch, a date window
    // filtered by status, a quoted reference, one customer's history, one
    // vehicle's history, and one booking on its own.
    //
    // THERE IS NO FREE-TEXT SEARCH, and none is added here. A booking has no name
    // to search; its lookup key is the reference, and findByReference() answers
    // that exactly. A LIKE scan over customer names or plates would need a joined
    // read model the repository does not offer, so inventing a search() that
    // scanned nothing useful would be worse than not having one.
    //
    // referenceExists(), countAll() and countForCustomer() stay unexposed: the
    // generator uses the first, and nothing asks the other two.
    // -----------------------------------------------------------------------

    /**
     * Every booking at a branch, in any status.
     *
     * Cancelled and no-show bookings are included: they are the branch's record
     * of what did not happen, and hiding them would misreport the day.
     *
     * @return PaginatedResult<Booking>
     */
    public function list(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        return $this->bookings->findAll($branchId, $pagination);
    }

    /**
     * The defining query of the product (ADR-001): a branch's bookings in the
     * given statuses whose window starts inside the range, ordered by start.
     *
     * This is what a day view and a calendar are built on. An empty status list
     * means any status — the filter is absent, not empty.
     *
     * @param list<BookingStatus> $statuses
     *
     * @return PaginatedResult<Booking>
     */
    public function scheduledBetween(
        BranchId $branchId,
        array $statuses,
        DateRange $range,
        Pagination $pagination
    ): PaginatedResult {
        return $this->bookings->findScheduledBetween($branchId, $statuses, $range, $pagination);
    }

    /**
     * The booking holding a reference at a branch, or null.
     *
     * The counter's lookup: a customer quotes "BK-000123" on the phone. Scoped to
     * the branch because references are numbered per branch, not globally, so the
     * same reference can legitimately exist at two locations.
     */
    public function findByReference(BranchId $branchId, BookingReference $reference): ?Booking
    {
        return $this->bookings->findByReference($branchId, $reference);
    }

    /**
     * One customer's booking history.
     *
     * @return PaginatedResult<Booking>
     */
    public function listForCustomer(
        BranchId $branchId,
        CustomerId $customerId,
        Pagination $pagination
    ): PaginatedResult {
        return $this->bookings->findForCustomer($branchId, $customerId, $pagination);
    }

    /**
     * One vehicle's booking history — what has been done to this car.
     *
     * @return PaginatedResult<Booking>
     */
    public function listForVehicle(
        BranchId $branchId,
        VehicleId $vehicleId,
        Pagination $pagination
    ): PaginatedResult {
        return $this->bookings->findForVehicle($branchId, $vehicleId, $pagination);
    }

    /**
     * @throws BookingNotFoundException
     */
    public function get(BookingId $id): Booking
    {
        return $this->bookings->get($id);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Saves inside a transaction, but only when the aggregate actually changed.
     *
     * Recorded events are released post-commit (ADR-010); the repository
     * dispatches them and this service only bounds the transaction.
     *
     * THE GUARD MATTERS MORE HERE THAN ANYWHERE ELSE. Every status transition
     * either changes the status or throws, so those always have an event to
     * release. But reschedule() and replaceLines() are deliberately no-op safe —
     * a move to the identical instant and an unchanged line-up both return
     * without recording — and save() does not merely update one row: it
     * re-synchronises the child line rows too. Writing on a no-op would delete
     * and reinsert every line to store byte-identical data. The absence of a
     * recorded event is taken as proof there is nothing to persist, the same
     * approach as every other application service in the project.
     */
    private function persistIfChanged(Booking $booking): void
    {
        if (!$booking->hasRecordedEvents()) {
            return;
        }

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
