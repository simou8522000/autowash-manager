<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Inventory;

use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Inventory\Exception\InventoryItemNotFoundException;
use AutoWashManager\Domain\Inventory\Exception\InventoryItemPersistenceException;
use AutoWashManager\Domain\Inventory\InventoryItem;
use AutoWashManager\Domain\Inventory\InventoryItemId;
use AutoWashManager\Domain\Inventory\InventoryItemRepositoryInterface;
use AutoWashManager\Domain\Inventory\InventoryItemStatus;
use AutoWashManager\Domain\Shared\ComparableName;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use wpdb;

/**
 * wpdb-backed inventory repository. Branch-scoped, following the Service/WashBay
 * pattern.
 *
 * A SINGLE-ROW AGGREGATE, SO NO TRANSACTION HERE. An item is one row with no
 * child entities, so the base class's helpers are used directly. Write boundaries
 * for this module are opened by the application service, so recorded events are
 * released only after the commit (ADR-010).
 *
 * ORDERING IS DETERMINISTIC. `display_order` is operator-chosen and not unique,
 * so name and id break ties — without them a page of equally-ordered items would
 * shuffle between requests and pagination would drop or repeat rows.
 *
 * activeNameExists() constrains to status = active, which is what implements name
 * re-use: a discontinued item neither answers the duplicate check nor blocks a
 * replacement taking its name. It ANSWERS the uniqueness question; refusing a
 * duplicate is the application service's decision.
 *
 * NO delete() (ADR-018): discontinuing is deactivate() on the entity.
 *
 * @extends AbstractRepository<InventoryItem>
 */
final class WpdbInventoryItemRepository extends AbstractRepository implements InventoryItemRepositoryInterface
{
    private const ORDER_BY = '`display_order` ASC, `name` ASC, `id` ASC';

    public function __construct(
        wpdb $wpdb,
        LoggerInterface $logger,
        private readonly InventoryItemMapper $mapper,
        private readonly EventDispatcherInterface $events,
    ) {
        parent::__construct($wpdb, $logger);
    }

    protected function table(): string
    {
        return Tables::inventory();
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): InventoryItem
    {
        return $this->mapper->toEntity($row);
    }

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    public function save(InventoryItem $item): void
    {
        $item->isPersisted() ? $this->update($item) : $this->insert($item);

        foreach ($item->releaseEvents() as $event) {
            $this->events->dispatch($event);
        }
    }

    /**
     * @throws InventoryItemPersistenceException
     */
    private function insert(InventoryItem $item): void
    {
        $id = $this->insertRow($this->mapper->toRow($item), $this->mapper->rowFormats());

        if (null === $id) {
            throw InventoryItemPersistenceException::writeFailed('insert', $this->wpdb->last_error);
        }

        $item->assignId(InventoryItemId::fromInt($id));

        $this->logger->info(
            'Inventory item created.',
            [
                'inventory_item_id' => $id,
                'branch_id'         => $item->branchId()->toInt(),
            ]
        );
    }

    /**
     * @throws InventoryItemPersistenceException
     */
    private function update(InventoryItem $item): void
    {
        $id = $item->requireId();

        $updated = $this->updateById(
            $id->toInt(),
            $this->mapper->toUpdateRow($item),
            $this->mapper->updateFormats()
        );

        if (!$updated) {
            throw InventoryItemPersistenceException::writeFailed('update', $this->wpdb->last_error);
        }

        $this->logger->info('Inventory item updated.', ['inventory_item_id' => $id->toInt()]);
    }

    // -----------------------------------------------------------------------
    // Reading — surrogate key (unscoped)
    // -----------------------------------------------------------------------

    public function get(InventoryItemId $id): InventoryItem
    {
        $item = $this->find($id);

        if (null === $item) {
            throw InventoryItemNotFoundException::withId($id);
        }

        return $item;
    }

    public function find(InventoryItemId $id): ?InventoryItem
    {
        [$where, $params] = $this->unscopedWhere(['`id` = %d'], [$id->toInt()]);

        return $this->fetchEntity($where, $params);
    }

    // -----------------------------------------------------------------------
    // Reading — branch-scoped
    // -----------------------------------------------------------------------

    public function activeNameExists(BranchId $branchId, string $name, ?InventoryItemId $excluding = null): bool
    {
        $conditions = ['`name_comparable` = %s', '`status` = %s'];
        $params     = [ComparableName::from($name)->value(), InventoryItemStatus::Active->value];

        if (null !== $excluding) {
            $conditions[] = '`id` <> %d';
            $params[]     = $excluding->toInt();
        }

        [$where, $bound] = $this->scopedWhere($conditions, $params, $branchId);

        return $this->existsWhere($where, $bound);
    }

    /**
     * @return PaginatedResult<InventoryItem>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    /**
     * @return PaginatedResult<InventoryItem>
     */
    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere(
            ['`status` = %s'],
            [InventoryItemStatus::Active->value],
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
            [InventoryItemStatus::Active->value],
            $branchId
        );

        return $this->countWhere($where, $params);
    }
}
