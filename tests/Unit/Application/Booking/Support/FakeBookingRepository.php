<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Booking\Support;

use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingRepositoryInterface;
use AutoWashManager\Domain\Booking\Exception\BookingNotFoundException;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Vehicle\VehicleId;
use LogicException;
use RuntimeException;

/**
 * In-memory booking repository that honours the two parts of the contract the
 * application service actually depends on:
 *
 *   - on insert, it assigns the generated id back to the aggregate;
 *   - after a successful write, it releases the aggregate's recorded events
 *     (ADR-010) rather than leaving them buffered.
 *
 * It also records whether each save happened while a transaction was active, so
 * a test can prove the service never writes outside a boundary.
 *
 * Query methods that this service does not use throw rather than returning empty
 * results — a silent empty answer would let a future service call go unnoticed.
 */
final class FakeBookingRepository implements BookingRepositoryInterface
{
    public int $saveCount = 0;

    /** @var list<bool> */
    public array $activeDuringSave = [];

    /** @var list<EventInterface> */
    public array $released = [];

    /** @var array<int, Booking> */
    private array $store = [];

    private int $nextId = 1;

    /**
     * When set, save() throws — used to prove the transaction rolls back and the
     * failure propagates.
     */
    public ?RuntimeException $failOnSave = null;

    public function __construct(
        private readonly ?FakeTransaction $transaction = null,
    ) {
    }

    public function save(Booking $booking): void
    {
        ++$this->saveCount;
        $this->activeDuringSave[] = $this->transaction?->active ?? false;

        if (null !== $this->failOnSave) {
            throw $this->failOnSave;
        }

        if (!$booking->isPersisted()) {
            $booking->assignId(BookingId::fromInt($this->nextId));
            ++$this->nextId;
        }

        $this->store[$booking->requireId()->toInt()] = $booking;

        foreach ($booking->releaseEvents() as $event) {
            $this->released[] = $event;
        }
    }

    public function get(BookingId $id): Booking
    {
        return $this->store[$id->toInt()] ?? throw BookingNotFoundException::withId($id);
    }

    public function find(BookingId $id): ?Booking
    {
        return $this->store[$id->toInt()] ?? null;
    }

    public function referenceExists(BranchId $branchId, BookingReference $reference): bool
    {
        foreach ($this->store as $booking) {
            if (
                $booking->branchId()->equals($branchId)
                && $booking->reference()->equals($reference)
            ) {
                return true;
            }
        }

        return false;
    }

    public function findByReference(BranchId $branchId, BookingReference $reference): ?Booking
    {
        foreach ($this->store as $booking) {
            if (
                $booking->branchId()->equals($branchId)
                && $booking->reference()->equals($reference)
            ) {
                return $booking;
            }
        }

        return null;
    }

    /**
     * Places a booking into the store without going through save(), so a test can
     * start from an existing booking without recording a save.
     */
    public function seed(Booking $booking): void
    {
        $this->store[$booking->requireId()->toInt()] = $booking;
        $booking->releaseEvents();
    }

    /**
     * @return list<class-string>
     */
    public function releasedClasses(): array
    {
        return array_map(static fn (EventInterface $e): string => $e::class, $this->released);
    }

    public function findForCustomer(
        BranchId $branchId,
        CustomerId $customerId,
        Pagination $pagination,
    ): PaginatedResult {
        throw new LogicException('findForCustomer() is not exercised by these tests.');
    }

    public function findForVehicle(
        BranchId $branchId,
        VehicleId $vehicleId,
        Pagination $pagination,
    ): PaginatedResult {
        throw new LogicException('findForVehicle() is not exercised by these tests.');
    }

    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        throw new LogicException('findAll() is not exercised by these tests.');
    }

    public function findScheduledBetween(
        BranchId $branchId,
        array $statuses,
        DateRange $range,
        Pagination $pagination,
    ): PaginatedResult {
        throw new LogicException('findScheduledBetween() is not exercised by these tests.');
    }

    public function countAll(BranchId $branchId): int
    {
        throw new LogicException('countAll() is not exercised by these tests.');
    }

    public function countForCustomer(BranchId $branchId, CustomerId $customerId): int
    {
        throw new LogicException('countForCustomer() is not exercised by these tests.');
    }
}
