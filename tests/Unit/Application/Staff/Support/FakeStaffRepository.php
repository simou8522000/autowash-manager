<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Staff\Support;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Staff\Exception\StaffNotFoundException;
use AutoWashManager\Domain\Staff\Staff;
use AutoWashManager\Domain\Staff\StaffId;
use AutoWashManager\Domain\Staff\StaffRepositoryInterface;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use LogicException;
use RuntimeException;

/**
 * In-memory staff repository honouring the parts of the contract the application
 * service depends on: it assigns the generated id on insert and releases
 * recorded events after a successful write (ADR-010).
 *
 * It also records whether each save happened while a transaction was active, so
 * a test can prove the service never writes outside a boundary.
 *
 * findAll() is implemented because the service's read API delegates to it. The
 * remaining queries are not exercised and throw rather than returning empty
 * results — a silent empty answer would let a future call go unnoticed.
 */
final class FakeStaffRepository implements StaffRepositoryInterface
{
    public int $saveCount = 0;

    /** @var list<bool> */
    public array $activeDuringSave = [];

    /** @var list<EventInterface> */
    public array $released = [];

    /** @var array<int, Staff> */
    private array $store = [];

    private int $nextId = 1;

    public ?RuntimeException $failOnSave = null;

    public function __construct(
        private readonly ?FakeTransaction $transaction = null,
    ) {
    }

    public function save(Staff $staff): void
    {
        ++$this->saveCount;
        $this->activeDuringSave[] = $this->transaction?->active ?? false;

        if (null !== $this->failOnSave) {
            throw $this->failOnSave;
        }

        if (!$staff->isPersisted()) {
            $staff->assignId(StaffId::fromInt($this->nextId));
            ++$this->nextId;
        }

        $this->store[$staff->requireId()->toInt()] = $staff;

        foreach ($staff->releaseEvents() as $event) {
            $this->released[] = $event;
        }
    }

    public function get(StaffId $id): Staff
    {
        return $this->store[$id->toInt()] ?? throw StaffNotFoundException::withId($id);
    }

    public function find(StaffId $id): ?Staff
    {
        return $this->store[$id->toInt()] ?? null;
    }

    /**
     * @return list<class-string>
     */
    public function releasedClasses(): array
    {
        return array_map(static fn (EventInterface $e): string => $e::class, $this->released);
    }

    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        $matching = array_values(array_filter(
            $this->store,
            static fn (Staff $s): bool => $s->branchId()->equals($branchId)
        ));

        return PaginatedResult::of($matching, count($matching), $pagination);
    }

    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        throw new LogicException('findActive() is not exercised by these tests.');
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
