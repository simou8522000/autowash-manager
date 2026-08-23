<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Booking\Support;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PhoneNumber;
use LogicException;

/**
 * In-memory customer lookup. BookingService only calls get(), to derive the
 * branch and to check the customer is active.
 */
final class FakeCustomerRepository implements CustomerRepositoryInterface
{
    /** @var array<int, Customer> */
    private array $store = [];

    public function add(Customer $customer): void
    {
        $this->store[$customer->requireId()->toInt()] = $customer;
    }

    public function get(CustomerId $id): Customer
    {
        return $this->store[$id->toInt()] ?? throw CustomerNotFoundException::withId($id);
    }

    public function find(CustomerId $id): ?Customer
    {
        return $this->store[$id->toInt()] ?? null;
    }

    public function save(Customer $customer): void
    {
        throw new LogicException('save() is not exercised by these tests.');
    }

    public function findByPhone(BranchId $branchId, PhoneNumber $phone): ?Customer
    {
        throw new LogicException('findByPhone() is not exercised by these tests.');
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

    public function phoneExists(BranchId $branchId, PhoneNumber $phone, ?CustomerId $excluding = null): bool
    {
        throw new LogicException('phoneExists() is not exercised by these tests.');
    }

    public function countAll(BranchId $branchId): int
    {
        throw new LogicException('countAll() is not exercised by these tests.');
    }

    public function countActive(BranchId $branchId): int
    {
        throw new LogicException('countActive() is not exercised by these tests.');
    }

    public function countCreatedBetween(BranchId $branchId, DateRange $range): int
    {
        throw new LogicException('countCreatedBetween() is not exercised by these tests.');
    }
}
