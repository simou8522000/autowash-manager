<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Inventory;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Inventory\Event\InventoryItemCreated;
use AutoWashManager\Domain\Inventory\Event\InventoryItemUpdated;
use AutoWashManager\Domain\Inventory\InventoryItem;
use AutoWashManager\Domain\Inventory\InventoryItemId;
use AutoWashManager\Domain\Inventory\InventoryItemStatus;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use PHPUnit\Framework\TestCase;

/**
 * Creation, validation, stock movement, low-stock derivation and lifecycle.
 *
 * @covers \AutoWashManager\Domain\Inventory\InventoryItem
 */
final class InventoryItemTest extends TestCase
{
    private const BRANCH = 1;

    public function testANewItemIsActiveAndNotPersisted(): void
    {
        $item = $this->item(stock: 12, minimum: 5);

        $this->assertSame(InventoryItemStatus::Active, $item->status());
        $this->assertFalse($item->isPersisted());
        $this->assertInstanceOf(InventoryItemCreated::class, $item->releaseEvents()[0]);
    }

    public function testNameAndUnitAreNormalisedAndRequired(): void
    {
        $item = InventoryItem::create(BranchId::fromInt(self::BRANCH), '  Car   Shampoo ', '  L ', 1, 0);

        $this->assertSame('Car Shampoo', $item->name());
        $this->assertSame('L', $item->unit());
    }

    public function testAnEmptyNameIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        InventoryItem::create(BranchId::fromInt(self::BRANCH), '   ', 'L', 1, 0);
    }

    public function testNegativeQuantitiesAreRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        InventoryItem::create(BranchId::fromInt(self::BRANCH), 'Wax', 'L', -1, 0);
    }

    public function testLowStockIsDerivedFromStockAndMinimum(): void
    {
        $this->assertTrue($this->item(stock: 5, minimum: 5)->isLowStock());
        $this->assertTrue($this->item(stock: 3, minimum: 5)->isLowStock());
        $this->assertFalse($this->item(stock: 6, minimum: 5)->isLowStock());
    }

    public function testAdjustStockAppliesASignedDeltaAndRecordsAnUpdate(): void
    {
        $item = $this->persistedItem(stock: 10, minimum: 5);
        $item->releaseEvents(); // drop the buffered creation event

        $item->adjustStock(-4);
        $this->assertSame(6, $item->stock());

        $item->adjustStock(+9);
        $this->assertSame(15, $item->stock());

        $events = $item->releaseEvents();
        $this->assertNotEmpty($events);
        $this->assertContainsOnlyInstancesOf(InventoryItemUpdated::class, $events);
    }

    public function testAdjustStockCannotDriveStockNegative(): void
    {
        $item = $this->persistedItem(stock: 3, minimum: 1);

        $this->expectException(InvalidValueException::class);
        $item->adjustStock(-4);
    }

    public function testAZeroDeltaIsANoOp(): void
    {
        $item = $this->persistedItem(stock: 3, minimum: 1);
        $item->releaseEvents();

        $item->adjustStock(0);

        $this->assertSame(3, $item->stock());
        $this->assertFalse($item->hasRecordedEvents());
    }

    public function testDeactivationAndReactivationAreIdempotent(): void
    {
        $item = $this->persistedItem(stock: 3, minimum: 1);
        $item->releaseEvents();

        $item->deactivate();
        $this->assertFalse($item->isActive());
        $item->deactivate();

        $item->activate();
        $this->assertTrue($item->isActive());

        // create + first deactivate + activate = 2 lifecycle events after the
        // released creation event; the second deactivate was a no-op.
        $this->assertCount(2, $item->releaseEvents());
    }

    // ---------------------------------------------------------------------

    private function item(int $stock, int $minimum): InventoryItem
    {
        return InventoryItem::create(BranchId::fromInt(self::BRANCH), 'Car Shampoo', 'L', $stock, $minimum);
    }

    private function persistedItem(int $stock, int $minimum): InventoryItem
    {
        $item = $this->item($stock, $minimum);
        $item->assignId(InventoryItemId::fromInt(1));

        return $item;
    }
}
