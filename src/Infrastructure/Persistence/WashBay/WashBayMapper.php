<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\WashBay;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\WashBay\WashBay;
use AutoWashManager\Domain\WashBay\WashBayId;
use AutoWashManager\Domain\WashBay\WashBayStatus;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Translates between a WashBay entity and its database row.
 *
 * Single table, no child rows, no serializer, and — unlike StaffMapper — no
 * nullable value object either. Every column is required, so this is the
 * flattest mapper in the project: the same shape as ServiceMapper with the money
 * and visibility columns removed.
 *
 * AN UNRECOGNISED STATUS READS AS INACTIVE. A hand-edited or imported row with a
 * status this version does not know must not silently join the branch's usable
 * capacity; failing closed keeps an unknown value out of it. Same posture as
 * ServiceMapper, StaffMapper and VehicleMapper.
 *
 * NO VALIDATION IS REPEATED HERE. reconstitute() is the aggregate's storage
 * door: it takes what was stored and rebuilds it verbatim, without re-running the
 * label normalisation or the display-order check that create() applies. A stored
 * row was already validated on the way in, and re-validating it on the way out
 * would make a historical row unloadable the day a rule tightens.
 *
 * wpdb returns every column as a string; nothing here assumes a native type.
 * Timestamps are 'Y-m-d H:i:s' and always read back as UTC.
 */
final class WashBayMapper
{
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    public function toEntity(array $row): WashBay
    {
        return WashBay::reconstitute(
            id: WashBayId::fromScalar($this->requireScalar($row, 'id')),
            branchId: BranchId::fromScalar($this->requireScalar($row, 'branch_id')),
            name: (string) ($row['name'] ?? ''),
            status: WashBayStatus::tryFrom((string) ($row['status'] ?? '')) ?? WashBayStatus::Inactive,
            displayOrder: (int) ($row['display_order'] ?? 0),
            createdAt: $this->toDateTime($row['created_at'] ?? null),
            updatedAt: $this->toDateTime($row['updated_at'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(WashBay $washBay): array
    {
        return [
            'branch_id'     => $washBay->branchId()->toInt(),
            'name'          => $washBay->name(),
            'name_comparable' => $washBay->comparableName(),
            'status'        => $washBay->status()->value,
            'display_order' => $washBay->displayOrder(),
            'created_at'    => $washBay->createdAt()->format(self::DATETIME_FORMAT),
            'updated_at'    => $washBay->updatedAt()->format(self::DATETIME_FORMAT),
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
    public function toUpdateRow(WashBay $washBay): array
    {
        $row = $this->toRow($washBay);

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
            'Wash bay row',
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
