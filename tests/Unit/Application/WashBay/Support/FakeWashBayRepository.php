<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\WashBay\Support;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\WashBay\Exception\WashBayNotFoundException;
use AutoWashManager\Domain\WashBay\WashBay;
use AutoWashManager\Domain\WashBay\WashBayId;
use AutoWashManager\Domain\WashBay\WashBayRepositoryInterface;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use LogicException;
use RuntimeException;

/**
 * In-memory wash bay repository honouring the parts of the contract the
 * application service depends on: it assigns the generated id on insert and
 * releases recorded events after a successful write (ADR-010).
 *
 * It also records whether each save happened while a transaction was active, so
 * a test can prove the service never writes outside a boundary.
 *
 * activeNameExists() compares labels case-sensitively, matching
 * FakeServiceRepository. That is a simplification: the real implementation will
 * inherit the storage engine's collation, which is the divergence already
 * recorded against the Service module. These tests therefore prove the service
 * ASKS the question at the right moments — never how the question is answered.
 *
 * findAll() is implemented because the service's read API delegates to it. The
 * remaining queries are not exercised and throw rather than returning empty
 * results — a silent empty answer would let a future call go unnoticed.
 */
final class FakeWashBayRepository implements WashBayRepositoryInterface
{
    public int $saveCount = 0;

    /** @var list<bool> */
    public array $activeDuringSave = [];

    /** @var list<EventInterface> */
    public array $released = [];

    public int $nameChecks = 0;

    /** @var array<int, WashBay> */
    private array $store = [];

    private int $nextId = 1;

    public ?RuntimeException $failOnSave = null;

    public function __construct(
        private readonly ?FakeTransaction $transaction = null,
    ) {
    }

    public function save(WashBay $washBay): void
    {
        ++$this->saveCount;
        $this->activeDuringSave[] = $this->transaction?->active ?? false;

        if (null !== $this->failOnSave) {
            throw $this->failOnSave;
        }

        if (!$washBay->isPersisted()) {
            $washBay->assignId(WashBayId::fromInt($this->nextId));
            ++$this->nextId;
        }

        $this->store[$washBay->requireId()->toInt()] = $washBay;

        foreach ($washBay->releaseEvents() as $event) {
            $this->released[] = $event;
        }
    }

    public function get(WashBayId $id): WashBay
    {
        return $this->store[$id->toInt()] ?? throw WashBayNotFoundException::withId($id);
    }

    public function find(WashBayId $id): ?WashBay
    {
        return $this->store[$id->toInt()] ?? null;
    }

    public function activeNameExists(BranchId $branchId, string $name, ?WashBayId $excluding = null): bool
    {
        ++$this->nameChecks;

        foreach ($this->store as $washBay) {
            if (!$washBay->branchId()->equals($branchId) || !$washBay->isActive()) {
                continue;
            }

            if (null !== $excluding && $washBay->requireId()->equals($excluding)) {
                continue;
            }

            if ($washBay->name() === $name) {
                return true;
            }
        }

        return false;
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
            static fn (WashBay $b): bool => $b->branchId()->equals($branchId)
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
