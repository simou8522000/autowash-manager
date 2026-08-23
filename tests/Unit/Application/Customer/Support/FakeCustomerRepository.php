<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Customer\Support;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use LogicException;
use RuntimeException;

/**
 * In-memory customer repository honouring the parts of the contract the
 * application service depends on: it assigns the generated id on insert and
 * releases recorded events after a successful write (ADR-010).
 *
 * It also records whether each save happened while a transaction was active, so
 * a test can prove the service never writes outside a boundary.
 *
 * WHY A SECOND FAKE EXISTS. Booking and Vehicle already share a
 * FakeCustomerRepository, but that one is a read-only stand-in: its save()
 * throws, it assigns no ids and it releases no events, because those tests only
 * ever look customers up. Teaching it to write would change the collaborator
 * two other suites depend on; this one is the writable counterpart, shaped like
 * FakeStaffRepository and FakeWashBayRepository.
 *
 * phoneExists() compares on the E.164 value, which is how the real repository
 * stores and queries a number. findAll() and search() are implemented because
 * the service's read API delegates to them; search() matches the display name
 * and the number case-insensitively, standing in for the real SQL LIKE. The
 * remaining queries are not exercised and throw rather than returning empty
 * results — a silent empty answer would let a future call go unnoticed.
 */
final class FakeCustomerRepository implements CustomerRepositoryInterface
{
    public int $saveCount = 0;

    /** @var list<bool> */
    public array $activeDuringSave = [];

    /** @var list<EventInterface> */
    public array $released = [];

    public ?RuntimeException $failOnSave = null;

    /** @var array<int, Customer> */
    private array $store = [];

    private int $nextId = 1;

    public function __construct(
        private readonly ?FakeTransaction $transaction = null,
    ) {
    }

    public function save(Customer $customer): void
    {
        ++$this->saveCount;
        $this->activeDuringSave[] = $this->transaction?->active ?? false;

        if (null !== $this->failOnSave) {
            throw $this->failOnSave;
        }

        if (!$customer->isPersisted()) {
            $customer->assignId(CustomerId::fromInt($this->nextId));
            ++$this->nextId;
        }

        $this->store[$customer->requireId()->toInt()] = $customer;

        foreach ($customer->releaseEvents() as $event) {
            $this->released[] = $event;
        }
    }

    public function get(CustomerId $id): Customer
    {
        return $this->store[$id->toInt()] ?? throw CustomerNotFoundException::withId($id);
    }

    public function find(CustomerId $id): ?Customer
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

    public function phoneExists(BranchId $branchId, PhoneNumber $phone, ?CustomerId $excluding = null): bool
    {
        foreach ($this->store as $id => $customer) {
            if (null !== $excluding && $id === $excluding->toInt()) {
                continue;
            }

            if ($customer->branchId()->equals($branchId) && $customer->phone()->e164 === $phone->e164) {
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
            static function (Customer $c) use ($needle): bool {
                if ('' === $needle) {
                    return true;
                }

                return str_contains(mb_strtolower($c->name()->displayName()), $needle)
                    || str_contains($c->phone()->e164, $needle);
            }
        ));

        return PaginatedResult::of($matching, count($matching), $pagination);
    }

    public function findByPhone(BranchId $branchId, PhoneNumber $phone): ?Customer
    {
        throw new LogicException('findByPhone() is not exercised by these tests.');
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

    public function countCreatedBetween(BranchId $branchId, DateRange $range): int
    {
        return count(array_filter(
            $this->atBranch($branchId),
            static fn (Customer $c): bool => $c->createdAt() >= $range->start && $c->createdAt() < $range->end
        ));
    }

    /**
     * @return list<Customer>
     */
    private function atBranch(BranchId $branchId): array
    {
        return array_values(array_filter(
            $this->store,
            static fn (Customer $c): bool => $c->branchId()->equals($branchId)
        ));
    }
}
