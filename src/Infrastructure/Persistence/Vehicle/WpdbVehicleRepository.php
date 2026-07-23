<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Vehicle;

use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Vehicle\Exception\VehicleNotFoundException;
use AutoWashManager\Domain\Vehicle\Exception\VehiclePersistenceException;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleRepositoryInterface;
use AutoWashManager\Domain\Vehicle\VehicleStatus;
use wpdb;

/**
 * wpdb-backed vehicle repository. Branch-scoped, following the Customer pattern.
 *
 * Inherits the default `branch_id` scoping column. Collection and business-key
 * queries use scopedWhere(); find/get by surrogate id use unscopedWhere().
 *
 * findByPlate and activePlateExists constrain to status = active, which is what
 * implements plate re-use: a deactivated vehicle neither answers a plate lookup
 * nor counts toward the duplicate check.
 *
 * @extends AbstractRepository<Vehicle>
 */
final class WpdbVehicleRepository extends AbstractRepository implements VehicleRepositoryInterface
{
    private const ORDER_BY = '`plate_comparable` ASC, `id` ASC';

    public function __construct(
        wpdb $wpdb,
        LoggerInterface $logger,
        private readonly VehicleMapper $mapper,
        private readonly EventDispatcherInterface $events,
    ) {
        parent::__construct($wpdb, $logger);
    }

    protected function table(): string
    {
        return Tables::vehicles();
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): Vehicle
    {
        return $this->mapper->toEntity($row);
    }

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    public function save(Vehicle $vehicle): void
    {
        $vehicle->isPersisted() ? $this->update($vehicle) : $this->insert($vehicle);

        foreach ($vehicle->releaseEvents() as $event) {
            $this->events->dispatch($event);
        }
    }

    /**
     * @throws VehiclePersistenceException
     */
    private function insert(Vehicle $vehicle): void
    {
        $id = $this->insertRow($this->mapper->toRow($vehicle), $this->mapper->rowFormats());

        if (null === $id) {
            throw VehiclePersistenceException::writeFailed('insert', $this->wpdb->last_error);
        }

        $vehicle->assignId(VehicleId::fromInt($id));

        $this->logger->info(
            'Vehicle created.',
            [
                'vehicle_id'  => $id,
                'branch_id'   => $vehicle->branchId()->toInt(),
                'customer_id' => $vehicle->customerId()->toInt(),
            ]
        );
    }

    /**
     * @throws VehiclePersistenceException
     */
    private function update(Vehicle $vehicle): void
    {
        $id = $vehicle->requireId();

        $updated = $this->updateById(
            $id->toInt(),
            $this->mapper->toUpdateRow($vehicle),
            $this->mapper->updateFormats()
        );

        if (!$updated) {
            throw VehiclePersistenceException::writeFailed('update', $this->wpdb->last_error);
        }

        $this->logger->info('Vehicle updated.', ['vehicle_id' => $id->toInt()]);
    }

    // -----------------------------------------------------------------------
    // Reading — surrogate key (unscoped)
    // -----------------------------------------------------------------------

    public function get(VehicleId $id): Vehicle
    {
        $vehicle = $this->find($id);

        if (null === $vehicle) {
            throw VehicleNotFoundException::withId($id);
        }

        return $vehicle;
    }

    public function find(VehicleId $id): ?Vehicle
    {
        [$where, $params] = $this->unscopedWhere(['`id` = %d'], [$id->toInt()]);

        return $this->fetchEntity($where, $params);
    }

    // -----------------------------------------------------------------------
    // Reading — branch-scoped
    // -----------------------------------------------------------------------

    public function findByPlate(BranchId $branchId, PlateNumber $plate): ?Vehicle
    {
        [$where, $params] = $this->scopedWhere(
            ['`plate_comparable` = %s', '`status` = %s'],
            [$plate->comparable(), VehicleStatus::Active->value],
            $branchId
        );

        return $this->fetchEntity($where, $params);
    }

    public function activePlateExists(BranchId $branchId, PlateNumber $plate, ?VehicleId $excluding = null): bool
    {
        $conditions = ['`plate_comparable` = %s', '`status` = %s'];
        $params     = [$plate->comparable(), VehicleStatus::Active->value];

        if (null !== $excluding) {
            $conditions[] = '`id` <> %d';
            $params[]     = $excluding->toInt();
        }

        [$where, $bound] = $this->scopedWhere($conditions, $params, $branchId);

        return $this->existsWhere($where, $bound);
    }

    /**
     * @return PaginatedResult<Vehicle>
     */
    public function findForCustomer(BranchId $branchId, CustomerId $customerId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere(['`customer_id` = %d'], [$customerId->toInt()], $branchId);

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    /**
     * @return PaginatedResult<Vehicle>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    /**
     * @return PaginatedResult<Vehicle>
     */
    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere(['`status` = %s'], [VehicleStatus::Active->value], $branchId);

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    /**
     * @return PaginatedResult<Vehicle>
     */
    public function search(BranchId $branchId, string $term, Pagination $pagination): PaginatedResult
    {
        $like = '%' . $this->wpdb->esc_like(trim($term)) . '%';

        [$where, $params] = $this->scopedWhere(
            ['(`plate_comparable` LIKE %s OR `make` LIKE %s OR `model` LIKE %s)'],
            [$like, $like, $like],
            $branchId
        );

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    public function countForCustomer(BranchId $branchId, CustomerId $customerId): int
    {
        [$where, $params] = $this->scopedWhere(['`customer_id` = %d'], [$customerId->toInt()], $branchId);

        return $this->countWhere($where, $params);
    }

    public function countAll(BranchId $branchId): int
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        return $this->countWhere($where, $params);
    }

    public function countActive(BranchId $branchId): int
    {
        [$where, $params] = $this->scopedWhere(['`status` = %s'], [VehicleStatus::Active->value], $branchId);

        return $this->countWhere($where, $params);
    }
}
