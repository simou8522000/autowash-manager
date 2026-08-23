<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Inventory;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Inventory\InventoryItem;
use AutoWashManager\Domain\Inventory\InventoryItemId;
use AutoWashManager\Domain\Inventory\InventoryItemStatus;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Translates between an InventoryItem entity and its database row.
 *
 * Single table, no child rows, no money. The same flat shape as WashBayMapper
 * with the extra stock columns added.
 *
 * AN UNRECOGNISED STATUS READS AS INACTIVE — a hand-edited or imported row with a
 * status this version does not know must not silently rejoin tracked inventory.
 * reconstitute() re-runs no validation: a stored row was validated on the way in.
 *
 * wpdb returns every column as a string; nothing here assumes a native type.
 * Timestamps are 'Y-m-d H:i:s' and always read back as UTC.
 */
final class InventoryItemMapper
{
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    public function toEntity(array $row): InventoryItem
    {
        return InventoryItem::reconstitute(
            id: InventoryItemId::fromScalar($this->requireScalar($row, 'id')),
            branchId: BranchId::fromScalar($this->requireScalar($row, 'branch_id')),
            name: (string) ($row['name'] ?? ''),
            unit: (string) ($row['unit'] ?? ''),
            stock: (int) ($row['stock'] ?? 0),
            minimum: (int) ($row['minimum'] ?? 0),
            status: InventoryItemStatus::tryFrom((string) ($row['status'] ?? '')) ?? InventoryItemStatus::Inactive,
            displayOrder: (int) ($row['display_order'] ?? 0),
            createdAt: $this->toDateTime($row['created_at'] ?? null),
            updatedAt: $this->toDateTime($row['updated_at'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(InventoryItem $item): array
    {
        return [
            'branch_id'       => $item->branchId()->toInt(),
            'name'            => $item->name(),
            'name_comparable' => $item->comparableName(),
            'unit'            => $item->unit(),
            'stock'           => $item->stock(),
            'minimum'         => $item->minimum(),
            'status'          => $item->status()->value,
            'display_order'   => $item->displayOrder(),
            'created_at'      => $item->createdAt()->format(self::DATETIME_FORMAT),
            'updated_at'      => $item->updatedAt()->format(self::DATETIME_FORMAT),
        ];
    }

    /**
     * wpdb format specifiers, in the same order as toRow().
     *
     * @return list<string>
     */
    public function rowFormats(): array
    {
        return [
            '%d', // branch_id
            '%s', // name
            '%s', // name_comparable
            '%s', // unit
            '%d', // stock
            '%d', // minimum
            '%s', // status
            '%d', // display_order
            '%s', // created_at
            '%s', // updated_at
        ];
    }

    /**
     * The update payload omits created_at, which is set once and never moves.
     *
     * @return array<string, mixed>
     */
    public function toUpdateRow(InventoryItem $item): array
    {
        $row = $this->toRow($item);

        unset($row['created_at']);

        return $row;
    }

    /**
     * @return list<string>
     */
    public function updateFormats(): array
    {
        $formats = $this->rowFormats();

        array_splice($formats, -2, 1); // drop created_at

        return array_values($formats);
    }

    // -----------------------------------------------------------------------

    private function toDateTime(mixed $value): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        $raw = $this->nullableString($value);

        if (null === $raw) {
            return new DateTimeImmutable('now', $utc);
        }

        $parsed = DateTimeImmutable::createFromFormat(self::DATETIME_FORMAT, $raw, $utc);

        return false === $parsed ? new DateTimeImmutable('now', $utc) : $parsed;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    private function requireScalar(array $row, string $column): int|string
    {
        $value = $row[$column] ?? null;

        if (is_int($value) || is_string($value)) {
            return $value;
        }

        throw InvalidValueException::because(
            'Inventory item row',
            sprintf('is missing the required column "%s"', $column)
        );
    }

    private function nullableString(mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }

        $string = trim((string) $value);

        return '' === $string ? null : $string;
    }
}
