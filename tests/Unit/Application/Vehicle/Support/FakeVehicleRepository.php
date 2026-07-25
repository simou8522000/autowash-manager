<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Vehicle\Support;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Vehicle\Exception\VehicleNotFoundException;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleRepositoryInterface;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use LogicException;
use RuntimeException;

/**
 * In-memory vehicle repository honouring the parts of the contract the
 * application service depends on: it assigns the generated id on insert and
 * releases recorded events after a successful write (ADR-010).
 *
 * It also records whether each save happened while a transaction was active, so
 * a test can prove the service never writes outside a boundary.
 *
 * WHY A SECOND FAKE EXISTS. Booking already shares a FakeVehicleRepository, but
 * that one is a read-only stand-in: its save() throws, it assigns no ids and it
 * releases no events, because those tests only ever look vehicles up. Teaching it
 * to write would change a collaborator another suite depends on; this is the
 * writable counterpart, shaped like FakeCustomerRepository.
 *
 * activePlateExists() matches on the plate's COMPARABLE form and considers only
 * ACTIVE vehicles — the two properties the whole plate rule rests on. A fake that
 * compared display forms would let "ABC 1234" and "abc-1234" coexist and the
 * duplicate tests would pass while the rule was broken.
 *
 * findAll(), search() and findForCustomer() are implemented because the service's
 * read API delegates to them; search() matches plate, make and model — not colour
 * — mirroring the real SQL. The remaining queries throw rather than returning
 * empty results, so a future call cannot go unnoticed.
 */
final class FakeVehicleRepository implements VehicleRepositoryInterface
{
    public int $saveCount = 0;

    /** @var list<bool> */
    public array $activeDuringSave = [];

    /** @var list<EventInterface> */
    public array $released = [];

    public ?RuntimeException $failOnSave = null;

    /** @var array<int, Vehicle> */
    private array $store = [];

    private int $nextId = 1;

    public function __construct(
        private readonly ?FakeTransaction $transaction = null,
    ) {
    }

    public function save(Vehicle $vehicle): void
    {
        ++$this->saveCount;
        $this->activeDuringSave[] = $this->transaction?->active ?? false;

        if (null !== $this->failOnSave) {
            throw $this->failOnSave;
        }

        if (!$vehicle->isPersisted()) {
            $vehicle->assignId(VehicleId::fromInt($this->nextId));
            ++$this->nextId;
        }

        $this->store[$vehicle->requireId()->toInt()] = $vehicle;

        foreach ($vehicle->releaseEvents() as $event) {
            $this->released[] = $event;
        }
    }

    public function get(VehicleId $id): Vehicle
    {
        return $this->store[$id->toInt()] ?? throw VehicleNotFoundException::withId($id);
    }

    public function find(VehicleId $id): ?Vehicle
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

    public function activePlateExists(BranchId $branchId, PlateNumber $plate, ?VehicleId $excluding = null): bool
    {
        foreach ($this->store as $id => $vehicle) {
            if (null !== $excluding && $id === $excluding->toInt()) {
                continue;
            }

            if (
                $vehicle->isActive()
                && $vehicle->branchId()->equals($branchId)
                && $vehicle->plate()->comparable() === $plate->comparable()
            ) {
                return true;
            }
        }

        return false;
    }

    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        $matching = $this->atBranch($branchId);

        return PaginatedResult::of($matching, count($matching), $pagination);
    }

    public function search(BranchId $branchId, string $term, Pagination $pagination): PaginatedResult
    {
        $needle = mb_strtolower(trim($term));

        $matching = array_values(array_filter(
            $this->atBranch($branchId),
            static function (Vehicle $v) use ($needle): bool {
                if ('' === $needle) {
                    return true;
                }

                $haystack = mb_strtolower(
                    $v->plate()->display() . ' ' . (string) $v->make() . ' ' . (string) $v->model()
                );

                return str_contains($haystack, $needle);
            }
        ));

        return PaginatedResult::of($matching, count($matching), $pagination);
    }

    public function findForCustomer(
        BranchId $branchId,
        CustomerId $customerId,
        Pagination $pagination,
    ): PaginatedResult {
        $matching = array_values(array_filter(
            $this->atBranch($branchId),
            static fn (Vehicle $v): bool => $v->customerId()->equals($customerId)
        ));

        return PaginatedResult::of($matching, count($matching), $pagination);
    }

    public function findByPlate(BranchId $branchId, PlateNumber $plate): ?Vehicle
    {
        throw new LogicException('findByPlate() is not exercised by these tests.');
    }

    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        throw new LogicException('findActive() is not exercised by these tests.');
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

    /**
     * @return list<Vehicle>
     */
    private function atBranch(BranchId $branchId): array
    {
        return array_values(array_filter(
            $this->store,
            static fn (Vehicle $v): bool => $v->branchId()->equals($branchId)
        ));
    }
}
