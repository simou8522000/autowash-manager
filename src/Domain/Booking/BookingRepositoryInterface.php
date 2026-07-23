<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Vehicle\VehicleId;

/**
 * Persistence contract for bookings. Follows the Customer/Vehicle scoping rule
 * exactly.
 *
 * SCOPING:
 *   - find()/get() by BookingId are UNSCOPED — the surrogate id is globally
 *     unique and cannot leak a list.
 *   - Every collection and business-key query is BRANCH-SCOPED.
 *
 * THE WHOLE AGGREGATE. A booking is always loaded and saved with its lines;
 * there is no way to read or write a line on its own. save() covers insert and
 * update, synchronises the child lines, and releases the aggregate's recorded
 * events only after the write succeeds (ADR-010).
 *
 * THERE IS NO delete() (consistent with ADR-018). A booking that did not happen
 * is Cancelled or NoShow, and its history survives.
 *
 * AVAILABILITY IS DELIBERATELY ABSENT. v1 enforces no overlap rule because there
 * are no resources, bays, employees or capacity to contend for. When those
 * arrive, an overlap query is a NEW method — no signature here has to change, so
 * the public contract stays stable.
 */
interface BookingRepositoryInterface
{
    /**
     * Inserts or updates the booking and its lines, then dispatches its recorded
     * events (ADR-010). On insert the generated id is assigned back to the
     * aggregate.
     */
    public function save(Booking $booking): void;

    /**
     * @throws Exception\BookingNotFoundException
     */
    public function get(BookingId $id): Booking;

    public function find(BookingId $id): ?Booking;

    /**
     * Whether a reference is already taken at a branch, WITHOUT hydrating the
     * aggregate.
     *
     * This exists for the reference generator, which needs a cheap uniqueness
     * probe and possibly several of them on collision. Loading a whole booking —
     * row plus lines — to answer a yes/no question would be wasteful in exactly
     * the path that runs on every booking creation.
     */
    public function referenceExists(BranchId $branchId, BookingReference $reference): bool;

    /**
     * The booking holding a reference at a branch, or null. Use this when the
     * booking itself is needed; use referenceExists() for a mere uniqueness check.
     */
    public function findByReference(BranchId $branchId, BookingReference $reference): ?Booking;

    /**
     * @return PaginatedResult<Booking>
     */
    public function findForCustomer(
        BranchId $branchId,
        CustomerId $customerId,
        Pagination $pagination,
    ): PaginatedResult;

    /**
     * @return PaginatedResult<Booking>
     */
    public function findForVehicle(
        BranchId $branchId,
        VehicleId $vehicleId,
        Pagination $pagination,
    ): PaginatedResult;

    /**
     * @return PaginatedResult<Booking>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult;

    /**
     * The defining query of the product (ADR-001): the bookings of a branch, in
     * the given statuses, whose scheduled window starts inside the range, ordered
     * by start. This is what the calendar and the day view are built on, and what
     * the (branch_id, status, scheduled_start) index exists to serve.
     *
     * An empty status list means "any status".
     *
     * @param list<BookingStatus> $statuses
     *
     * @return PaginatedResult<Booking>
     */
    public function findScheduledBetween(
        BranchId $branchId,
        array $statuses,
        DateRange $range,
        Pagination $pagination,
    ): PaginatedResult;

    public function countAll(BranchId $branchId): int;

    public function countForCustomer(BranchId $branchId, CustomerId $customerId): int;
}
