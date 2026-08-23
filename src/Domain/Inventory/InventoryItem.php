<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Inventory;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Inventory\Event\InventoryItemActivated;
use AutoWashManager\Domain\Inventory\Event\InventoryItemCreated;
use AutoWashManager\Domain\Inventory\Event\InventoryItemDeactivated;
use AutoWashManager\Domain\Inventory\Event\InventoryItemUpdated;
use AutoWashManager\Domain\Shared\Aggregate\AggregateRoot;
use AutoWashManager\Domain\Shared\Aggregate\HasTimestamps;
use AutoWashManager\Domain\Shared\Aggregate\RecordsDomainEvents;
use AutoWashManager\Domain\Shared\ComparableName;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A consumable a branch stocks — shampoo, wax, microfibre cloths. Aggregate root.
 *
 * WHAT IT IS FOR. It answers one operational question: "how much of this do we
 * have, and are we about to run out?" Everything here serves that; nothing else
 * is admitted.
 *
 * QUANTITIES ARE WHOLE UNITS IN THE ITEM'S OWN UNIT. `unit` is a free label ("L",
 * "pcs", "bottles") and `stock`/`minimum` are counts in that unit. This is
 * deliberately not money and carries no currency — §10.5's integer-money rule is
 * about avoiding float drift on cash, and a stock count is already an integer.
 * Fractional stock (2.5 L) is a real future need but a different model (a smaller
 * base unit, or a decimal), so it is left out rather than faked with a float.
 *
 * LOW STOCK IS DERIVED, NEVER STORED. isLowStock() compares stock against the
 * minimum at read time. A stored "low" flag would be a second source of truth
 * that goes wrong the first time a quantity moves — the same reason a bay stores
 * no occupancy and a payment stores no "reconciled" flag.
 *
 * STOCK MOVES ONLY THROUGH adjustStock(). There is no public setter that assigns
 * an arbitrary quantity blindly; a caller states a delta (+received, −consumed),
 * and the aggregate refuses a move that would drive stock negative. A physical
 * count that must overwrite the figure is a separate, explicit recount operation,
 * not this path.
 *
 * NAMES ARE UNIQUE AMONG ACTIVE ITEMS at a branch — two active "Car Shampoo" rows
 * are a data-entry mistake. The rule is enforced in the application layer via
 * activeNameExists(), the same seam Service, Vehicle and WashBay use, because the
 * aggregate cannot see its siblings.
 *
 * BRANCH IS IMMUTABLE; a discontinued item is deactivated, never deleted
 * (ADR-018). Events are recorded, not dispatched (ADR-010).
 */
final class InventoryItem implements AggregateRoot
{
    use RecordsDomainEvents;
    use HasTimestamps;

    private const MAX_NAME_LENGTH = 150;
    private const MAX_UNIT_LENGTH = 20;

    private function __construct(
        private ?InventoryItemId $id,
        private readonly BranchId $branchId,
        private string $name,
        private string $unit,
        private int $stock,
        private int $minimum,
        private InventoryItemStatus $status,
        private int $displayOrder,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ) {
        $this->createdAt = $createdAt;
        $this->updatedAt = $updatedAt;
    }

    // -----------------------------------------------------------------------
    // Construction
    // -----------------------------------------------------------------------

    /**
     * Adds a consumable to a branch's inventory. Records InventoryItemCreated.
     *
     * @throws InvalidValueException When the name or unit is empty, or a quantity
     *                               is negative.
     */
    public static function create(
        BranchId $branchId,
        string $name,
        string $unit,
        int $stock,
        int $minimum,
        int $displayOrder = 0,
        ?DateTimeImmutable $now = null,
    ): self {
        $timestamp = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));

        $item = new self(
            id: null,
            branchId: $branchId,
            name: self::normaliseName($name),
            unit: self::normaliseUnit($unit),
            stock: self::validateQuantity($stock, 'stock'),
            minimum: self::validateQuantity($minimum, 'minimum'),
            status: InventoryItemStatus::Active,
            displayOrder: self::validateDisplayOrder($displayOrder),
            createdAt: $timestamp,
            updatedAt: $timestamp,
        );

        $item->recordThat(new InventoryItemCreated(
            inventoryItemId: 0,
            branchId: $branchId->toInt(),
        ));

        return $item;
    }

    /**
     * Rebuilds an item from storage. Records no events.
     *
     * @internal Repository mapper only.
     */
    public static function reconstitute(
        InventoryItemId $id,
        BranchId $branchId,
        string $name,
        string $unit,
        int $stock,
        int $minimum,
        InventoryItemStatus $status,
        int $displayOrder,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            branchId: $branchId,
            name: $name,
            unit: $unit,
            stock: $stock,
            minimum: $minimum,
            status: $status,
            displayOrder: $displayOrder,
            createdAt: self::toUtc($createdAt),
            updatedAt: self::toUtc($updatedAt),
        );
    }

    // -----------------------------------------------------------------------
    // Identity
    // -----------------------------------------------------------------------

    public function id(): ?InventoryItemId
    {
        return $this->id;
    }

    /**
     * @throws InvalidValueException When not yet persisted.
     */
    public function requireId(): InventoryItemId
    {
        if (null === $this->id) {
            throw InvalidValueException::because('Inventory item', 'has not been persisted yet and has no identifier');
        }

        return $this->id;
    }

    public function isPersisted(): bool
    {
        return null !== $this->id;
    }

    /**
     * @throws InvalidValueException When already assigned.
     *
     * @internal Repository only, immediately after INSERT.
     */
    public function assignId(InventoryItemId $id): void
    {
        if (null !== $this->id) {
            throw InvalidValueException::because(
                'Inventory item',
                'already has an identifier and cannot be reassigned'
            );
        }

        $this->id = $id;
        $this->backfillAggregateId($id->toInt());
    }

    // -----------------------------------------------------------------------
    // Accessors
    // -----------------------------------------------------------------------

    public function branchId(): BranchId
    {
        return $this->branchId;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * The form the duplicate-name rule matches on. Derived, so it can never drift
     * from the name it describes; the repository persists it into an indexed
     * column purely so the check does not scan the branch's items on a write path.
     */
    public function comparableName(): string
    {
        return ComparableName::from($this->name)->value();
    }

    public function unit(): string
    {
        return $this->unit;
    }

    public function stock(): int
    {
        return $this->stock;
    }

    public function minimum(): int
    {
        return $this->minimum;
    }

    public function isLowStock(): bool
    {
        return $this->stock <= $this->minimum;
    }

    public function status(): InventoryItemStatus
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    public function displayOrder(): int
    {
        return $this->displayOrder;
    }

    // -----------------------------------------------------------------------
    // Behaviour
    // -----------------------------------------------------------------------

    /**
     * @throws InvalidValueException When the name is empty.
     */
    public function rename(string $name, ?DateTimeImmutable $now = null): void
    {
        $normalised = self::normaliseName($name);

        if ($normalised === $this->name) {
            return;
        }

        $this->name = $normalised;
        $this->recordUpdate(['name'], $now);
    }

    /**
     * @throws InvalidValueException When the unit is empty.
     */
    public function changeUnit(string $unit, ?DateTimeImmutable $now = null): void
    {
        $normalised = self::normaliseUnit($unit);

        if ($normalised === $this->unit) {
            return;
        }

        $this->unit = $normalised;
        $this->recordUpdate(['unit'], $now);
    }

    /**
     * Applies a signed change to stock: positive for received, negative for
     * consumed. A delta of zero is a no-op.
     *
     * @throws InvalidValueException When the change would drive stock negative.
     */
    public function adjustStock(int $delta, ?DateTimeImmutable $now = null): void
    {
        if (0 === $delta) {
            return;
        }

        $next = $this->stock + $delta;

        if ($next < 0) {
            throw InvalidValueException::because(
                'Inventory stock',
                'cannot be reduced below zero',
                (string) $next
            );
        }

        $this->stock = $next;
        $this->recordUpdate(['stock'], $now);
    }

    /**
     * @throws InvalidValueException When the minimum is negative.
     */
    public function changeMinimum(int $minimum, ?DateTimeImmutable $now = null): void
    {
        $validated = self::validateQuantity($minimum, 'minimum');

        if ($validated === $this->minimum) {
            return;
        }

        $this->minimum = $validated;
        $this->recordUpdate(['minimum'], $now);
    }

    /**
     * @throws InvalidValueException When the order is negative.
     */
    public function changeDisplayOrder(int $displayOrder, ?DateTimeImmutable $now = null): void
    {
        $validated = self::validateDisplayOrder($displayOrder);

        if ($validated === $this->displayOrder) {
            return;
        }

        $this->displayOrder = $validated;
        $this->recordUpdate(['display_order'], $now);
    }

    /**
     * Returns a discontinued item to tracked inventory. Idempotent.
     */
    public function activate(?DateTimeImmutable $now = null): void
    {
        if ($this->status->isActive()) {
            return;
        }

        $this->status = InventoryItemStatus::Active;
        $this->touch($now);

        $this->recordThat(new InventoryItemActivated(
            inventoryItemId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
        ));
    }

    /**
     * Discontinues the item. Idempotent. This is the only removal there is.
     */
    public function deactivate(?DateTimeImmutable $now = null): void
    {
        if (!$this->status->isActive()) {
            return;
        }

        $this->status = InventoryItemStatus::Inactive;
        $this->touch($now);

        $this->recordThat(new InventoryItemDeactivated(
            inventoryItemId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
        ));
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * @param list<string> $fields
     */
    private function recordUpdate(array $fields, ?DateTimeImmutable $now): void
    {
        $this->touch($now);

        $itemId   = $this->id?->toInt() ?? 0;
        $branchId = $this->branchId->toInt();

        $merged = false;
        $this->mapRecordedEvents(
            static function (EventInterface $event) use (&$merged, $fields, $itemId, $branchId): EventInterface {
                if ($merged || !$event instanceof InventoryItemUpdated) {
                    return $event;
                }

                $merged = true;

                return new InventoryItemUpdated(
                    inventoryItemId: $itemId,
                    branchId: $branchId,
                    changedFields: array_values(array_unique([...$event->changedFields, ...$fields])),
                );
            }
        );

        if (!$merged) {
            $this->recordThat(new InventoryItemUpdated(
                inventoryItemId: $itemId,
                branchId: $branchId,
                changedFields: $fields,
            ));
        }
    }

    /**
     * @throws InvalidValueException
     */
    private static function normaliseName(string $name): string
    {
        $trimmed = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        if ('' === $trimmed) {
            throw InvalidValueException::because('Inventory item name', 'must not be empty');
        }

        return mb_substr($trimmed, 0, self::MAX_NAME_LENGTH);
    }

    /**
     * @throws InvalidValueException
     */
    private static function normaliseUnit(string $unit): string
    {
        $trimmed = trim(preg_replace('/\s+/u', ' ', $unit) ?? '');

        if ('' === $trimmed) {
            throw InvalidValueException::because('Inventory item unit', 'must not be empty');
        }

        return mb_substr($trimmed, 0, self::MAX_UNIT_LENGTH);
    }

    /**
     * @throws InvalidValueException
     */
    private static function validateQuantity(int $quantity, string $label): int
    {
        if ($quantity < 0) {
            throw InvalidValueException::because(
                sprintf('Inventory %s', $label),
                'must not be negative',
                (string) $quantity
            );
        }

        return $quantity;
    }

    /**
     * @throws InvalidValueException
     */
    private static function validateDisplayOrder(int $displayOrder): int
    {
        if ($displayOrder < 0) {
            throw InvalidValueException::because(
                'Inventory item display order',
                'must not be negative',
                (string) $displayOrder
            );
        }

        return $displayOrder;
    }
}
