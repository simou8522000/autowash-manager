<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Booking\Support;

use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use LogicException;

/**
 * In-memory branch lookup. BookingService only ever calls get(), to read the
 * branch's active flag and its currency.
 */
final class FakeBranchRepository implements BranchRepositoryInterface
{
    /** @var array<int, Branch> */
    private array $store = [];

    public function add(Branch $branch): void
    {
        $this->store[$branch->requireId()->toInt()] = $branch;
    }

    public function get(BranchId $id): Branch
    {
        return $this->store[$id->toInt()] ?? throw BranchNotFoundException::withId($id);
    }

    public function find(BranchId $id): ?Branch
    {
        return $this->store[$id->toInt()] ?? null;
    }

    public function save(Branch $branch): void
    {
        throw new LogicException('save() is not exercised by these tests.');
    }

    public function findBySlug(Slug $slug): ?Branch
    {
        throw new LogicException('findBySlug() is not exercised by these tests.');
    }

    public function findDefault(): ?Branch
    {
        throw new LogicException('findDefault() is not exercised by these tests.');
    }

    public function findAll(Pagination $pagination): PaginatedResult
    {
        throw new LogicException('findAll() is not exercised by these tests.');
    }

    public function findActive(Pagination $pagination): PaginatedResult
    {
        throw new LogicException('findActive() is not exercised by these tests.');
    }

    public function slugExists(Slug $slug, ?BranchId $excluding = null): bool
    {
        throw new LogicException('slugExists() is not exercised by these tests.');
    }

    public function countAll(): int
    {
        throw new LogicException('countAll() is not exercised by these tests.');
    }

    public function countActive(): int
    {
        throw new LogicException('countActive() is not exercised by these tests.');
    }
}
