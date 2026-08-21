<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Inventory;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Persistence contract for inventory items. Follows the Service/WashBay scoping
 * rule exactly.
 *
 * SCOPING:
 *   - find()/get() by InventoryItemId are UNSCOPED — the surrogate id is globally
 *     unique and cannot leak a list.
 *   - Every collection and business-key query is BRANCH-SCOPED.
 *
 * NO delete() (ADR-018). A discontinued item is deactivated; the record and any
 * consumption history pointing at it survive.
 *
 * NO ENGINE-LEVEL UNIQUE NAME. activeNameExists() enforces "no two ACTIVE items
 * at a branch share a name" — which a database UNIQUE cannot express, since a
 * discontinued item must be free to keep its name while a replacement takes it.
 * Same shape and reasoning as WashBayRepositoryInterface::activeNameExists().
 *
 * NO SEPARATE LOW-STOCK QUERY. "Low stock" is stock ≤ minimum, derived per row;
 * the stock screen loads a branch's items and computes it. A dedicated query
 * (findLowStock) is an additive change if an alerting job ever needs one without
 * loading the list, but nothing needs it yet, so it is not invented here.
 */
interface InventoryItemRepositoryInterface
{
    /**
     * Inserts or updates, then dispatches the entity's recorded events (ADR-010).
     * On insert the generated id is assigned back to the aggregate.
     */
    public function save(InventoryItem $item): void;

    /**
     * @throws Exception\InventoryItemNotFoundException
     */
    public function get(InventoryItemId $id): InventoryItem;

    public function find(InventoryItemId $id): ?InventoryItem;

    /**
     * Whether an ACTIVE item already holds this name at the branch, optionally
     * ignoring one item (so a rename can check without matching itself).
     */
    public function activeNameExists(BranchId $branchId, string $name, ?InventoryItemId $excluding = null): bool;

    /**
     * Every item, including discontinued ones — the admin stock screen.
     *
     * @return PaginatedResult<InventoryItem>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult;

    /**
     * The branch's currently tracked consumables, in display order.
     *
     * @return PaginatedResult<InventoryItem>
     */
    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult;

    public function countAll(BranchId $branchId): int;

    public function countActive(BranchId $branchId): int;
}
