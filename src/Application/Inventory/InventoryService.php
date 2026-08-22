<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Inventory;

use AutoWashManager\Application\Inventory\Command\AdjustInventoryStock;
use AutoWashManager\Application\Inventory\Command\CreateInventoryItem;
use AutoWashManager\Application\Inventory\Exception\InventoryItemValidationException;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Inventory\Exception\InventoryItemNotFoundException;
use AutoWashManager\Domain\Inventory\InventoryItem;
use AutoWashManager\Domain\Inventory\InventoryItemId;
use AutoWashManager\Domain\Inventory\InventoryItemRepositoryInterface;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Application service for a branch's inventory.
 *
 * ORCHESTRATION ONLY, mirroring WashBayService. Every rule the aggregate can
 * enforce with data it already holds stays there: name/unit normalisation, the
 * not-negative and no-negative-stock checks, idempotent activation. This service
 * adds only the rules that need something the aggregate cannot see:
 *
 * 1. THE BRANCH must exist and be active before an item is added to it.
 * 2. NAME UNIQUENESS across the branch's active items, through the same
 *    activeNameExists() seam Service and WashBay use — the comparison owned by
 *    the repository, never done here.
 *
 * Every write runs inside transactional(), so recorded events are released only
 * after the commit (ADR-010). Depends only on Domain and Core contracts.
 */
final class InventoryService
{
    public function __construct(
        private readonly InventoryItemRepositoryInterface $items,
        private readonly BranchRepositoryInterface $branches,
        private readonly TransactionInterface $transactions,
    ) {
    }

    /**
     * Adds a consumable to a branch.
     *
     * @throws BranchNotFoundException          When the branch does not exist.
     * @throws InventoryItemValidationException When the branch is inactive or the
     *                                          name is taken by an active item.
     * @throws InvalidValueException            When the aggregate rejects a field.
     */
    public function create(CreateInventoryItem $command): InventoryItemId
    {
        $this->assertBranchAcceptsInventory($command->branchId);

        $item = InventoryItem::create(
            branchId: $command->branchId,
            name: $command->name,
            unit: $command->unit,
            stock: $command->stock,
            minimum: $command->minimum,
            displayOrder: $command->displayOrder,
        );

        $this->assertNameIsFree($command->branchId, $item->name());

        $this->transactions->transactional(function () use ($item): void {
            $this->items->save($item);
        });

        return $item->requireId();
    }

    /**
     * Applies a signed change to an item's stock.
     *
     * @throws InventoryItemNotFoundException
     * @throws InvalidValueException When the change would drive stock negative.
     */
    public function adjustStock(AdjustInventoryStock $command): void
    {
        $item = $this->items->get($command->itemId);

        $item->adjustStock($command->delta);

        $this->transactions->transactional(function () use ($item): void {
            $this->items->save($item);
        });
    }

    /**
     * A branch's items, discontinued ones included — the stock screen.
     *
     * @return PaginatedResult<InventoryItem>
     */
    public function list(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        return $this->items->findAll($branchId, $pagination);
    }

    /**
     * @throws InventoryItemNotFoundException
     */
    public function get(InventoryItemId $id): InventoryItem
    {
        return $this->items->get($id);
    }

    private function assertBranchAcceptsInventory(BranchId $branchId): void
    {
        if (!$this->branches->get($branchId)->isActive()) {
            throw InventoryItemValidationException::branchInactive($branchId);
        }
    }

    private function assertNameIsFree(BranchId $branchId, string $name): void
    {
        if ($this->items->activeNameExists($branchId, $name)) {
            throw InventoryItemValidationException::duplicateActiveName($branchId, $name);
        }
    }
}
