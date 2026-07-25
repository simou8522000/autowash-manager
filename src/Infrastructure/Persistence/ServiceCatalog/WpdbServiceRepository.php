<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\ServiceCatalog;

use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\ServiceCatalog\Exception\ServiceNotFoundException;
use AutoWashManager\Domain\ServiceCatalog\Exception\ServicePersistenceException;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\ServiceCatalog\ServiceRepositoryInterface;
use AutoWashManager\Domain\ServiceCatalog\ServiceStatus;
use AutoWashManager\Domain\Shared\ComparableName;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use wpdb;

/**
 * wpdb-backed catalogue repository. Branch-scoped, following the Vehicle pattern.
 *
 * SIMPLER THAN BOOKING, DELIBERATELY. A service is a single row with no child
 * entities, so there is no line synchronisation, no batched second query, and no
 * transaction injected here — the base class's fetchPage() is used directly
 * because hydrating row by row costs nothing when a row is the whole aggregate.
 *
 * ORDERING IS DETERMINISTIC. `display_order` is operator-chosen and frequently
 * duplicated, so name and id break ties. Without them a page of equally-ordered
 * services would shuffle between requests and pagination would silently drop or
 * repeat rows.
 *
 * activeNameExists() constrains to status = active, which is what implements
 * name re-use: a retired service neither answers the duplicate check nor blocks
 * a new service taking its name. This is the same shape, and the same reasoning,
 * as WpdbVehicleRepository::activePlateExists().
 *
 * NO delete() (ADR-018). Retirement is deactivate() on the entity.
 *
 * @extends AbstractRepository<Service>
 */
final class WpdbServiceRepository extends AbstractRepository implements ServiceRepositoryInterface
{
    private const ORDER_BY = '`display_order` ASC, `name` ASC, `id` ASC';

    public function __construct(
        wpdb $wpdb,
        LoggerInterface $logger,
        private readonly ServiceMapper $mapper,
        private readonly EventDispatcherInterface $events,
    ) {
        parent::__construct($wpdb, $logger);
    }

    protected function table(): string
    {
        return Tables::services();
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): Service
    {
        return $this->mapper->toEntity($row);
    }

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    public function save(Service $service): void
    {
        $service->isPersisted() ? $this->update($service) : $this->insert($service);

        foreach ($service->releaseEvents() as $event) {
            $this->events->dispatch($event);
        }
    }

    /**
     * @throws ServicePersistenceException
     */
    private function insert(Service $service): void
    {
        $id = $this->insertRow($this->mapper->toRow($service), $this->mapper->rowFormats());

        if (null === $id) {
            throw ServicePersistenceException::writeFailed('insert', $this->wpdb->last_error);
        }

        $service->assignId(ServiceId::fromInt($id));

        $this->logger->info(
            'Service created.',
            [
                'service_id' => $id,
                'branch_id'  => $service->branchId()->toInt(),
            ]
        );
    }

    /**
     * @throws ServicePersistenceException
     */
    private function update(Service $service): void
    {
        $id = $service->requireId();

        $updated = $this->updateById(
            $id->toInt(),
            $this->mapper->toUpdateRow($service),
            $this->mapper->updateFormats()
        );

        if (!$updated) {
            throw ServicePersistenceException::writeFailed('update', $this->wpdb->last_error);
        }

        $this->logger->info('Service updated.', ['service_id' => $id->toInt()]);
    }

    // -----------------------------------------------------------------------
    // Reading — surrogate key (unscoped)
    // -----------------------------------------------------------------------

    public function get(ServiceId $id): Service
    {
        $service = $this->find($id);

        if (null === $service) {
            throw ServiceNotFoundException::withId($id);
        }

        return $service;
    }

    public function find(ServiceId $id): ?Service
    {
        [$where, $params] = $this->unscopedWhere(['`id` = %d'], [$id->toInt()]);

        return $this->fetchEntity($where, $params);
    }

    // -----------------------------------------------------------------------
    // Reading — branch-scoped
    // -----------------------------------------------------------------------

    /**
     * Resolves several services in one query, for building booking snapshots.
     *
     * Branch-scoped, so an id belonging to another branch simply does not come
     * back — the caller compares what it asked for against what it received and
     * decides what a missing id means. Returned in catalogue order; the contract
     * promises no order, so callers key by id.
     *
     * @param list<ServiceId> $ids
     *
     * @return list<Service>
     */
    public function findManyByIds(BranchId $branchId, array $ids): array
    {
        $values = [];

        foreach ($ids as $id) {
            $values[] = $id->toInt();
        }

        $values = array_values(array_unique($values));

        if ($values === []) {
            return [];
        }

        [$where, $params] = $this->scopedWhere(
            [sprintf('`id` IN (%s)', implode(', ', array_fill(0, count($values), '%d')))],
            $values,
            $branchId
        );

        $sql = sprintf(
            'SELECT * FROM %s WHERE %s ORDER BY %s',
            $this->quotedTable(),
            $where,
            self::ORDER_BY
        );

        /** @var list<array<string, mixed>> $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $rows = $this->wpdb->get_results($this->prepare($sql, $params), ARRAY_A);

        $services = [];

        foreach ($rows as $row) {
            $services[] = $this->hydrate($row);
        }

        return $services;
    }

    public function activeNameExists(BranchId $branchId, string $name, ?ServiceId $excluding = null): bool
    {
        $conditions = ['`name_comparable` = %s', '`status` = %s'];
        $params     = [ComparableName::from($name)->value(), ServiceStatus::Active->value];

        if (null !== $excluding) {
            $conditions[] = '`id` <> %d';
            $params[]     = $excluding->toInt();
        }

        [$where, $bound] = $this->scopedWhere($conditions, $params, $branchId);

        return $this->existsWhere($where, $bound);
    }

    /**
     * @return PaginatedResult<Service>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    /**
     * @return PaginatedResult<Service>
     */
    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere(
            ['`status` = %s'],
            [ServiceStatus::Active->value],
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
            [ServiceStatus::Active->value],
            $branchId
        );

        return $this->countWhere($where, $params);
    }
}
