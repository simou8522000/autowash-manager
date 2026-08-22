<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Customer;

use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Domain\Customer\CustomerStatus;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Customer\Exception\CustomerPersistenceException;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PhoneNumber;
use wpdb;

/**
 * wpdb-backed customer repository.
 *
 * THE FIRST PRODUCTION CONSUMER OF BRANCH SCOPING. Unlike the branch repository
 * — which overrode branchColumn() to null because a branch has no parent branch
 * — this repository inherits the default `branch_id` column and uses
 * scopedWhere() on every collection and business-key query. Reads by surrogate
 * id use unscopedWhere(), because the CustomerId is globally unique and cannot
 * leak another branch's list (see the interface for the full rationale).
 *
 * Because this is the reference for every branch-scoped repository, the scoping
 * choices are made visibly here: each method's use of scopedWhere vs
 * unscopedWhere is the pattern later repositories copy.
 *
 * Events are released only after a confirmed write, upholding ADR-010.
 *
 * @extends AbstractRepository<Customer>
 */
final class WpdbCustomerRepository extends AbstractRepository implements CustomerRepositoryInterface
{
    private const ORDER_BY        = '`display_name` ASC, `id` ASC';
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        wpdb $wpdb,
        LoggerInterface $logger,
        private readonly CustomerMapper $mapper,
        private readonly EventDispatcherInterface $events,
    ) {
        parent::__construct($wpdb, $logger);
    }

    protected function table(): string
    {
        return Tables::customers();
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): Customer
    {
        return $this->mapper->toEntity($row);
    }

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    public function save(Customer $customer): void
    {
        $customer->isPersisted() ? $this->update($customer) : $this->insert($customer);

        foreach ($customer->releaseEvents() as $event) {
            $this->events->dispatch($event);
        }
    }

    /**
     * @throws CustomerPersistenceException
     */
    private function insert(Customer $customer): void
    {
        $this->assertPhoneAvailable($customer->branchId(), $customer->phone(), null);

        $id = $this->insertRow($this->mapper->toRow($customer), $this->mapper->rowFormats());

        if (null === $id) {
            throw CustomerPersistenceException::writeFailed('insert', $this->wpdb->last_error);
        }

        $customer->assignId(CustomerId::fromInt($id));

        $this->logger->info(
            'Customer created.',
            ['customer_id' => $id, 'branch_id' => $customer->branchId()->toInt()]
        );
    }

    /**
     * @throws CustomerPersistenceException
     */
    private function update(Customer $customer): void
    {
        $id = $customer->requireId();

        $this->assertPhoneAvailable($customer->branchId(), $customer->phone(), $id);

        $updated = $this->updateById(
            $id->toInt(),
            $this->mapper->toUpdateRow($customer),
            $this->mapper->updateFormats()
        );

        if (!$updated) {
            throw CustomerPersistenceException::writeFailed('update', $this->wpdb->last_error);
        }

        $this->logger->info('Customer updated.', ['customer_id' => $id->toInt()]);
    }

    /**
     * @throws CustomerPersistenceException
     */
    private function assertPhoneAvailable(BranchId $branchId, PhoneNumber $phone, ?CustomerId $excluding): void
    {
        if ($this->phoneExists($branchId, $phone, $excluding)) {
            throw CustomerPersistenceException::duplicatePhone($phone);
        }
    }

    // -----------------------------------------------------------------------
    // Reading — surrogate key (unscoped: the id is globally unique)
    // -----------------------------------------------------------------------

    public function get(CustomerId $id): Customer
    {
        $customer = $this->find($id);

        if (null === $customer) {
            throw CustomerNotFoundException::withId($id);
        }

        return $customer;
    }

    public function find(CustomerId $id): ?Customer
    {
        [$where, $params] = $this->unscopedWhere(['`id` = %d'], [$id->toInt()]);

        return $this->fetchEntity($where, $params);
    }

    // -----------------------------------------------------------------------
    // Reading — branch-scoped (the leak-prone queries)
    // -----------------------------------------------------------------------

    public function findByPhone(BranchId $branchId, PhoneNumber $phone): ?Customer
    {
        [$where, $params] = $this->scopedWhere(['`phone` = %s'], [$phone->e164], $branchId);

        return $this->fetchEntity($where, $params);
    }

    /**
     * @return PaginatedResult<Customer>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    /**
     * @return PaginatedResult<Customer>
     */
    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere(['`status` = %s'], [CustomerStatus::Active->value], $branchId);

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    /**
     * @return PaginatedResult<Customer>
     */
    public function search(BranchId $branchId, string $term, Pagination $pagination): PaginatedResult
    {
        $like = '%' . $this->wpdb->esc_like(trim($term)) . '%';

        [$where, $params] = $this->scopedWhere(
            ['(`display_name` LIKE %s OR `phone` LIKE %s)'],
            [$like, $like],
            $branchId
        );

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    public function phoneExists(BranchId $branchId, PhoneNumber $phone, ?CustomerId $excluding = null): bool
    {
        $conditions = ['`phone` = %s'];
        $params     = [$phone->e164];

        if (null !== $excluding) {
            $conditions[] = '`id` <> %d';
            $params[]     = $excluding->toInt();
        }

        [$where, $bound] = $this->scopedWhere($conditions, $params, $branchId);

        return $this->existsWhere($where, $bound);
    }

    public function countAll(BranchId $branchId): int
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        return $this->countWhere($where, $params);
    }

    public function countActive(BranchId $branchId): int
    {
        [$where, $params] = $this->scopedWhere(['`status` = %s'], [CustomerStatus::Active->value], $branchId);

        return $this->countWhere($where, $params);
    }

    public function countCreatedBetween(BranchId $branchId, DateRange $range): int
    {
        // `created_at` is stored as a `Y-m-d H:i:s` UTC string, so the bounds are
        // formatted the same way and compared lexicographically — the string
        // comparison is also a chronological one, the technique the range queries
        // in the booking and reporting repositories use.
        [$where, $params] = $this->scopedWhere(
            ['`created_at` >= %s', '`created_at` < %s'],
            [$range->start->format(self::DATETIME_FORMAT), $range->end->format(self::DATETIME_FORMAT)],
            $branchId
        );

        return $this->countWhere($where, $params);
    }
}
