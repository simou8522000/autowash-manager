<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Dashboard\Support;

use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingRepositoryInterface;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Vehicle\VehicleId;

/**
 * A thin decorator over a real fake booking repository that COUNTS the read
 * calls, so a test can prove the dashboard loads today's bookings exactly once
 * and never falls into a per-widget or per-status query.
 *
 * It wraps rather than replaces the fake so the actual filtering, ordering and
 * totals still come from the honest in-memory implementation — the counting is
 * the only thing added, and the shared fake is left untouched.
 */
final class RecordingBookingRepository implements BookingRepositoryInterface
{
    public int $scheduledBetweenCalls = 0;

    public int $findAllCalls = 0;

    public int $findForCustomerCalls = 0;

    public int $findForVehicleCalls = 0;

    public function __construct(
        private readonly BookingRepositoryInterface $inner,
    ) {
    }

    public function findScheduledBetween(
        BranchId $branchId,
        array $statuses,
        DateRange $range,
        Pagination $pagination,
    ): PaginatedResult {
        ++$this->scheduledBetweenCalls;

        return $this->inner->findScheduledBetween($branchId, $statuses, $range, $pagination);
    }

    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        ++$this->findAllCalls;

        return $this->inner->findAll($branchId, $pagination);
    }

    public function findForCustomer(
        BranchId $branchId,
        CustomerId $customerId,
        Pagination $pagination,
    ): PaginatedResult {
        ++$this->findForCustomerCalls;

        return $this->inner->findForCustomer($branchId, $customerId, $pagination);
    }

    public function findForVehicle(
        BranchId $branchId,
        VehicleId $vehicleId,
        Pagination $pagination,
    ): PaginatedResult {
        ++$this->findForVehicleCalls;

        return $this->inner->findForVehicle($branchId, $vehicleId, $pagination);
    }

    // -----------------------------------------------------------------------
    // Straight delegation — not part of what the dashboard exercises.
    // -----------------------------------------------------------------------

    public function save(Booking $booking): void
    {
        $this->inner->save($booking);
    }

    public function get(BookingId $id): Booking
    {
        return $this->inner->get($id);
    }

    public function find(BookingId $id): ?Booking
    {
        return $this->inner->find($id);
    }

    public function referenceExists(BranchId $branchId, BookingReference $reference): bool
    {
        return $this->inner->referenceExists($branchId, $reference);
    }

    public function findByReference(BranchId $branchId, BookingReference $reference): ?Booking
    {
        return $this->inner->findByReference($branchId, $reference);
    }

    public function countAll(BranchId $branchId): int
    {
        return $this->inner->countAll($branchId);
    }

    public function countForCustomer(BranchId $branchId, CustomerId $customerId): int
    {
        return $this->inner->countForCustomer($branchId, $customerId);
    }
}
