<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\ServiceCatalog\Support;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\ServiceCatalog\Exception\ServiceNotFoundException;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\ServiceCatalog\ServiceRepositoryInterface;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use LogicException;
use RuntimeException;

/**
 * In-memory service repository honouring the parts of the contract the
 * application service depends on: it assigns the generated id on insert and
 * releases recorded events after a successful write (ADR-010).
 *
 * It also records whether each save happened while a transaction was active, so
 * a test can prove the service never writes outside a boundary.
 *
 * Query methods the service does not use throw rather than returning empty
 * results — a silent empty answer would let a future call go unnoticed.
 */
final class FakeServiceRepository implements ServiceRepositoryInterface
{
    public int $saveCount = 0;

    /** @var list<bool> */
    public array $activeDuringSave = [];

    /** @var list<EventInterface> */
    public array $released = [];

    /** @var array<int, Service> */
    private array $store = [];

    private int $nextId = 1;

    public ?RuntimeException $failOnSave = null;

    public function __construct(
        private readonly ?FakeTransaction $transaction = null,
    ) {
    }

    public function save(Service $service): void
    {
        ++$this->saveCount;
        $this->activeDuringSave[] = $this->transaction?->active ?? false;

        if (null !== $this->failOnSave) {
            throw $this->failOnSave;
        }

        if (!$service->isPersisted()) {
            $service->assignId(ServiceId::fromInt($this->nextId));
            ++$this->nextId;
        }

        $this->store[$service->requireId()->toInt()] = $service;

        foreach ($service->releaseEvents() as $event) {
            $this->released[] = $event;
        }
    }

    public function get(ServiceId $id): Service
    {
        return $this->store[$id->toInt()] ?? throw ServiceNotFoundException::withId($id);
    }

    public function find(ServiceId $id): ?Service
    {
        return $this->store[$id->toInt()] ?? null;
    }

    /**
     * @param list<ServiceId> $ids
     *
     * @return list<Service>
     */
    public function findManyByIds(BranchId $branchId, array $ids): array
    {
        $wanted = [];

        foreach ($ids as $id) {
            $wanted[$id->toInt()] = true;
        }

        $found = [];

        foreach ($this->store as $service) {
            if (!$service->branchId()->equals($branchId)) {
                continue;
            }

            if (isset($wanted[$service->requireId()->toInt()])) {
                $found[] = $service;
            }
        }

        return $found;
    }

    public function activeNameExists(BranchId $branchId, string $name, ?ServiceId $excluding = null): bool
    {
        foreach ($this->store as $service) {
            if (!$service->branchId()->equals($branchId) || !$service->isActive()) {
                continue;
            }

            if (null !== $excluding && $service->requireId()->equals($excluding)) {
                continue;
            }

            if ($service->name() === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * Places a service into the store without recording a save, so a test can
     * start from existing catalogue state.
     */
    public function seed(Service $service): void
    {
        $this->store[$service->requireId()->toInt()] = $service;
        $service->releaseEvents();
    }

    /**
     * @return list<class-string>
     */
    public function releasedClasses(): array
    {
        return array_map(static fn (EventInterface $e): string => $e::class, $this->released);
    }

    /**
     * @return PaginatedResult<Service>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        $matching = array_values(array_filter(
            $this->store,
            static fn (Service $s): bool => $s->branchId()->equals($branchId)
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
