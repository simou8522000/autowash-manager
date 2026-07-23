<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Booking\Support;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Vehicle\Exception\VehicleNotFoundException;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleRepositoryInterface;
use LogicException;

/**
 * In-memory vehicle lookup. BookingService only calls get(), to check ownership,
 * branch agreement and the active flag.
 */
final class FakeVehicleRepository implements VehicleRepositoryInterface
{
    /** @var array<int, Vehicle> */
    private array $store = [];

    public function add(Vehicle $vehicle): void
    {
        $this->store[$vehicle->requireId()->toInt()] = $vehicle;
    }

    public function get(VehicleId $id): Vehicle
    {
        return $this->store[$id->toInt()] ?? throw VehicleNotFoundException::withId($id);
    }

    public function find(VehicleId $id): ?Vehicle
    {
        return $this->store[$id->toInt()] ?? null;
    }

    public function save(Vehicle $vehicle): void
    {
        throw new LogicException('save() is not exercised by these tests.');
    }

    public function findByPlate(BranchId $branchId, PlateNumber $plate): ?Vehicle
    {
        throw new LogicException('findByPlate() is not exercised by these tests.');
    }

    public function activePlateExists(BranchId $branchId, PlateNumber $plate, ?VehicleId $excluding = null): bool
    {
        throw new LogicException('activePlateExists() is not exercised by these tests.');
    }

    public function findForCustomer(
        BranchId $branchId,
        CustomerId $customerId,
        Pagination $pagination,
    ): PaginatedResult {
        throw new LogicException('findForCustomer() is not exercised by these tests.');
    }

    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        throw new LogicException('findAll() is not exercised by these tests.');
    }

    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        throw new LogicException('findActive() is not exercised by these tests.');
    }

    public function search(BranchId $branchId, string $term, Pagination $pagination): PaginatedResult
    {
        throw new LogicException('search() is not exercised by these tests.');
    }

    public function countForCustomer(BranchId $branchId, CustomerId $customerId): int
    {
        throw new LogicException('countForCustomer() is not exercised by these tests.');
    }

    public function countAll(BranchId $branchId): int
    {
        throw new LogicException('countAll() is not exercised by these tests.');
    }

    public function countActive(BranchId $branchId): int
    {
        throw new LogicException('countActive() is not exercised by these tests.');
    }
}
