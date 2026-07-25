<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Staff;

use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Staff\Exception\StaffNotFoundException;
use AutoWashManager\Domain\Staff\Exception\StaffPersistenceException;
use AutoWashManager\Domain\Staff\Staff;
use AutoWashManager\Domain\Staff\StaffId;
use AutoWashManager\Domain\Staff\StaffRepositoryInterface;
use AutoWashManager\Domain\Staff\StaffStatus;
use wpdb;

/**
 * wpdb-backed staff repository. Branch-scoped, following the Vehicle and Service
 * pattern.
 *
 * THE SIMPLEST REPOSITORY IN THE PROJECT. A staff record is a single row with no
 * child entities, no money, and no business-key lookup, so there is no line
 * synchronisation, no batched second query, and no transaction injected here —
 * the base class's fetchPage() is used directly because hydrating row by row
 * costs nothing when a row is the whole aggregate. Only Booking needs a
 * transaction inside the repository, because a booking spans two tables.
 *
 * ORDERING IS DETERMINISTIC. `display_order` is operator-chosen and frequently
 * duplicated, so name and id break ties. Without them a page of equally-ordered
 * staff would shuffle between requests and pagination would silently drop or
 * repeat rows.
 *
 * NO NAME LOOKUP, DELIBERATELY. Unlike Service there is no activeNameExists()
 * here, because staff names are not unique — two people called John Smith is
 * ordinary. The contract has no such method and this class adds none.
 *
 * NO delete() (ADR-018). A leaver is deactivated; the record and its history
 * survive.
 *
 * @extends AbstractRepository<Staff>
 */
final class WpdbStaffRepository extends AbstractRepository implements StaffRepositoryInterface
{
    private const ORDER_BY = '`display_order` ASC, `full_name` ASC, `id` ASC';

    public function __construct(
        wpdb $wpdb,
        LoggerInterface $logger,
        private readonly StaffMapper $mapper,
        private readonly EventDispatcherInterface $events,
    ) {
        parent::__construct($wpdb, $logger);
    }

    protected function table(): string
    {
        return Tables::staff();
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): Staff
    {
        return $this->mapper->toEntity($row);
    }

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    public function save(Staff $staff): void
    {
        $staff->isPersisted() ? $this->update($staff) : $this->insert($staff);

        foreach ($staff->releaseEvents() as $event) {
            $this->events->dispatch($event);
        }
    }

    /**
     * @throws StaffPersistenceException
     */
    private function insert(Staff $staff): void
    {
        $id = $this->insertRow($this->mapper->toRow($staff), $this->mapper->rowFormats());

        if (null === $id) {
            throw StaffPersistenceException::writeFailed('insert', $this->wpdb->last_error);
        }

        $staff->assignId(StaffId::fromInt($id));

        $this->logger->info(
            'Staff created.',
            [
                'staff_id'  => $id,
                'branch_id' => $staff->branchId()->toInt(),
            ]
        );
    }

    /**
     * @throws StaffPersistenceException
     */
    private function update(Staff $staff): void
    {
        $id = $staff->requireId();

        $updated = $this->updateById(
            $id->toInt(),
            $this->mapper->toUpdateRow($staff),
            $this->mapper->updateFormats()
        );

        if (!$updated) {
            throw StaffPersistenceException::writeFailed('update', $this->wpdb->last_error);
        }

        $this->logger->info('Staff updated.', ['staff_id' => $id->toInt()]);
    }

    // -----------------------------------------------------------------------
    // Reading — surrogate key (unscoped)
    // -----------------------------------------------------------------------

    public function get(StaffId $id): Staff
    {
        $staff = $this->find($id);

        if (null === $staff) {
            throw StaffNotFoundException::withId($id);
        }

        return $staff;
    }

    public function find(StaffId $id): ?Staff
    {
        [$where, $params] = $this->unscopedWhere(['`id` = %d'], [$id->toInt()]);

        return $this->fetchEntity($where, $params);
    }

    // -----------------------------------------------------------------------
    // Reading — branch-scoped
    // -----------------------------------------------------------------------

    /**
     * @return PaginatedResult<Staff>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    /**
     * @return PaginatedResult<Staff>
     */
    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere(
            ['`status` = %s'],
            [StaffStatus::Active->value],
            $branchId
        );

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    public function countAll(BranchId $branchId): int
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        return $this->countWhere($where, $params);
    }

    public function countActive(BranchId $branchId): int
    {
        [$where, $params] = $this->scopedWhere(
            ['`status` = %s'],
            [StaffStatus::Active->value],
            $branchId
        );

        return $this->countWhere($where, $params);
    }
}
