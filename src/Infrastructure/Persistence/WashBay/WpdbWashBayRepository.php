<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\WashBay;

use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\ComparableName;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\WashBay\Exception\WashBayNotFoundException;
use AutoWashManager\Domain\WashBay\Exception\WashBayPersistenceException;
use AutoWashManager\Domain\WashBay\WashBay;
use AutoWashManager\Domain\WashBay\WashBayId;
use AutoWashManager\Domain\WashBay\WashBayRepositoryInterface;
use AutoWashManager\Domain\WashBay\WashBayStatus;
use wpdb;

/**
 * wpdb-backed wash bay repository. Branch-scoped, following the Service and Staff
 * pattern.
 *
 * A SINGLE-ROW AGGREGATE, SO NO TRANSACTION HERE. A bay is one row with no child
 * entities, so there is no line synchronisation, no batched second query, and no
 * transaction injected into this class — the base class's fetchPage() is used
 * directly because hydrating row by row costs nothing when a row is the whole
 * aggregate. Only Booking needs a transaction inside the repository, because a
 * booking spans two tables. Write boundaries for this module are opened by the
 * application service.
 *
 * ORDERING IS DETERMINISTIC. `display_order` is operator-chosen and deliberately
 * not unique, so name and id break ties. Without them a page of equally-ordered
 * bays would shuffle between requests and pagination would silently drop or
 * repeat rows — the single most likely defect this module could ship, and the
 * reason the tie-break is a constant rather than a per-query afterthought.
 *
 * activeNameExists() constrains to status = active, which is what implements
 * label re-use: a decommissioned bay neither answers the duplicate check nor
 * blocks a rebuilt bay taking its label. Same shape and same reasoning as
 * WpdbServiceRepository::activeNameExists(). This method ANSWERS the uniqueness
 * question; it does not own the rule — refusing a duplicate is the application
 * service's decision.
 *
 * NO BUSINESS RULES LIVE HERE, and no query beyond the frozen contract exists.
 * There is deliberately no availability, occupancy or assignment query: those
 * span the booking table over a time range and belong to a later module's read
 * model, not to a repository whose own table cannot answer them.
 *
 * NO delete() (ADR-018). Decommissioning is deactivate() on the entity.
 *
 * @extends AbstractRepository<WashBay>
 */
final class WpdbWashBayRepository extends AbstractRepository implements WashBayRepositoryInterface
{
    private const ORDER_BY = '`display_order` ASC, `name` ASC, `id` ASC';

    public function __construct(
        wpdb $wpdb,
        LoggerInterface $logger,
        private readonly WashBayMapper $mapper,
        private readonly EventDispatcherInterface $events,
    ) {
        parent::__construct($wpdb, $logger);
    }

    protected function table(): string
    {
        return Tables::washBays();
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): WashBay
    {
        return $this->mapper->toEntity($row);
    }

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    /**
     * Writes the aggregate, then hands its recorded events to the dispatcher.
     *
     * Events are released only after the row is written (ADR-010), so a failed
     * write dispatches nothing. Ordering matters: the insert assigns the id
     * first, which backfills the created event, so no event can escape carrying
     * a zero.
     */
    public function save(WashBay $washBay): void
    {
        $washBay->isPersisted() ? $this->update($washBay) : $this->insert($washBay);

        foreach ($washBay->releaseEvents() as $event) {
            $this->events->dispatch($event);
        }
    }

    /**
     * @throws WashBayPersistenceException
     */
    private function insert(WashBay $washBay): void
    {
        $id = $this->insertRow($this->mapper->toRow($washBay), $this->mapper->rowFormats());

        if (null === $id) {
            throw WashBayPersistenceException::writeFailed('insert', $this->wpdb->last_error);
        }

        $washBay->assignId(WashBayId::fromInt($id));

        $this->logger->info(
            'Wash bay created.',
            [
                'wash_bay_id' => $id,
                'branch_id'   => $washBay->branchId()->toInt(),
            ]
        );
    }

    /**
     * @throws WashBayPersistenceException
     */
    private function update(WashBay $washBay): void
    {
        $id = $washBay->requireId();

        $updated = $this->updateById(
            $id->toInt(),
            $this->mapper->toUpdateRow($washBay),
            $this->mapper->updateFormats()
        );

        if (!$updated) {
            throw WashBayPersistenceException::writeFailed('update', $this->wpdb->last_error);
        }

        $this->logger->info('Wash bay updated.', ['wash_bay_id' => $id->toInt()]);
    }

    // -----------------------------------------------------------------------
    // Reading — surrogate key (unscoped)
    // -----------------------------------------------------------------------

    public function get(WashBayId $id): WashBay
    {
        $washBay = $this->find($id);

        if (null === $washBay) {
            throw WashBayNotFoundException::withId($id);
        }

        return $washBay;
    }

    public function find(WashBayId $id): ?WashBay
    {
        [$where, $params] = $this->unscopedWhere(['`id` = %d'], [$id->toInt()]);

        return $this->fetchEntity($where, $params);
    }

    // -----------------------------------------------------------------------
    // Reading — branch-scoped
    // -----------------------------------------------------------------------

    public function activeNameExists(BranchId $branchId, string $name, ?WashBayId $excluding = null): bool
    {
        $conditions = ['`name_comparable` = %s', '`status` = %s'];
        $params     = [ComparableName::from($name)->value(), WashBayStatus::Active->value];

        if (null !== $excluding) {
            $conditions[] = '`id` <> %d';
            $params[]     = $excluding->toInt();
        }

        [$where, $bound] = $this->scopedWhere($conditions, $params, $branchId);

        return $this->existsWhere($where, $bound);
    }

    /**
     * @return PaginatedResult<WashBay>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    /**
     * @return PaginatedResult<WashBay>
     */
    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere(
            ['`status` = %s'],
            [WashBayStatus::Active->value],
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
            [WashBayStatus::Active->value],
            $branchId
        );

        return $this->countWhere($where, $params);
    }
}
