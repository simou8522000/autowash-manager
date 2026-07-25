<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Branch\Support;

use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use RuntimeException;

/**
 * In-memory branch repository honouring the parts of the contract the
 * application service depends on: it assigns the generated id on insert and
 * releases recorded events after a successful write (ADR-010).
 *
 * A module-local double rather than the one under Booking/Support, which throws
 * on save(), slugExists() and every collection query — the exact methods this
 * service uses.
 */
final class FakeBranchRepository implements BranchRepositoryInterface
{
    public int $saveCount = 0;

    /** @var list<bool> */
    public array $activeDuringSave = [];

    /** @var list<EventInterface> */
    public array $released = [];

    public int $slugChecks = 0;

    /** @var array<int, Branch> */
    private array $store = [];

    private int $nextId = 1;

    public ?RuntimeException $failOnSave = null;

    public function __construct(
        private readonly ?FakeTransaction $transaction = null,
    ) {
    }

    public function save(Branch $branch): void
    {
        ++$this->saveCount;
        $this->activeDuringSave[] = $this->transaction?->active ?? false;

        if (null !== $this->failOnSave) {
            throw $this->failOnSave;
        }

        if (!$branch->isPersisted()) {
            $branch->assignId(BranchId::fromInt($this->nextId));
            ++$this->nextId;
        }

        $this->store[$branch->requireId()->toInt()] = $branch;

        foreach ($branch->releaseEvents() as $event) {
            $this->released[] = $event;
        }
    }

    public function get(BranchId $id): Branch
    {
        return $this->store[$id->toInt()] ?? throw BranchNotFoundException::withId($id);
    }

    public function find(BranchId $id): ?Branch
    {
        return $this->store[$id->toInt()] ?? null;
    }

    public function findBySlug(Slug $slug): ?Branch
    {
        foreach ($this->store as $branch) {
            if ($branch->slug()->value === $slug->value) {
                return $branch;
            }
        }

        return null;
    }

    public function findDefault(): ?Branch
    {
        foreach ($this->store as $branch) {
            if ($branch->isDefault()) {
                return $branch;
            }
        }

        return null;
    }

    public function slugExists(Slug $slug, ?BranchId $excluding = null): bool
    {
        ++$this->slugChecks;

        foreach ($this->store as $branch) {
            if (null !== $excluding && $branch->requireId()->equals($excluding)) {
                continue;
            }

            if ($branch->slug()->value === $slug->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return PaginatedResult<Branch>
     */
    public function findAll(Pagination $pagination): PaginatedResult
    {
        return PaginatedResult::of(array_values($this->store), count($this->store), $pagination);
    }

    /**
     * @return PaginatedResult<Branch>
     */
    public function findActive(Pagination $pagination): PaginatedResult
    {
        $active = array_values(array_filter(
            $this->store,
            static fn (Branch $b): bool => $b->isActive()
        ));

        return PaginatedResult::of($active, count($active), $pagination);
    }

    public function countAll(): int
    {
        return count($this->store);
    }

    public function countActive(): int
    {
        return count(array_filter($this->store, static fn (Branch $b): bool => $b->isActive()));
    }

    /**
     * Places a branch into the store without recording a save, so a test can
     * start from existing state.
     */
    public function seed(Branch $branch): void
    {
        $this->store[$branch->requireId()->toInt()] = $branch;
        $branch->releaseEvents();
    }

    /**
     * @return list<class-string>
     */
    public function releasedClasses(): array
    {
        return array_map(static fn (EventInterface $e): string => $e::class, $this->released);
    }
}
