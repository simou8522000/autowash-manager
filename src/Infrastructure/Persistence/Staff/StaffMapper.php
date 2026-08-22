<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Staff;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Staff\Staff;
use AutoWashManager\Domain\Staff\StaffId;
use AutoWashManager\Domain\Staff\StaffStatus;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Translates between a Staff entity and its database row.
 *
 * Single table, no child rows, no serializer — the same flat shape as
 * ServiceMapper.
 *
 * THE PHONE IS THE ONE SUBTLETY. Customer stores a required phone and can read
 * it back unconditionally; Staff's is nullable, so an absent number must survive
 * the round trip as null rather than becoming an empty PhoneNumber. Both
 * directions are handled explicitly: a null or blank column reads back as null,
 * and a null phone writes as NULL. It is stored in E.164 form — the same
 * canonical representation Customer uses — so the value object rebuilds
 * identically.
 *
 * AN UNRECOGNISED STATUS READS AS INACTIVE. A hand-edited or imported row with a
 * status this version does not know must not silently place someone on the active
 * roster; failing closed keeps an unknown value off it. Same posture as
 * VehicleMapper and ServiceMapper.
 *
 * wpdb returns every column as a string; nothing here assumes a native type.
 * Timestamps are 'Y-m-d H:i:s' and always read back as UTC.
 */
final class StaffMapper
{
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    public function toEntity(array $row): Staff
    {
        return Staff::reconstitute(
            id: StaffId::fromScalar($this->requireScalar($row, 'id')),
            branchId: BranchId::fromScalar($this->requireScalar($row, 'branch_id')),
            fullName: (string) ($row['full_name'] ?? ''),
            phone: $this->toPhone($row['phone'] ?? null),
            status: StaffStatus::tryFrom((string) ($row['status'] ?? '')) ?? StaffStatus::Inactive,
            displayOrder: (int) ($row['display_order'] ?? 0),
            role: $this->nullableString($row['role'] ?? null),
            commissionPct: (int) ($row['commission_pct'] ?? 0),
            createdAt: $this->toDateTime($row['created_at'] ?? null),
            updatedAt: $this->toDateTime($row['updated_at'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(Staff $staff): array
    {
        return [
            'branch_id'      => $staff->branchId()->toInt(),
            'full_name'      => $staff->fullName(),
            'phone'          => $staff->phone()?->e164,
            'status'         => $staff->status()->value,
            'display_order'  => $staff->displayOrder(),
            'role'           => $staff->role(),
            'commission_pct' => $staff->commissionPct(),
            'created_at'     => $staff->createdAt()->format(self::DATETIME_FORMAT),
            'updated_at'     => $staff->updatedAt()->format(self::DATETIME_FORMAT),
        ];
    }

    /**
     * wpdb format specifiers, in the same order as toRow(). `phone` is %s but
     * nullable — wpdb renders a null value as NULL regardless.
     *
     * @return list<string>
     */
    public function rowFormats(): array
    {
        return [
            '%d', // branch_id
            '%s', // full_name
            '%s', // phone
            '%s', // status
            '%d', // display_order
            '%s', // role
            '%d', // commission_pct
            '%s', // created_at
            '%s', // updated_at
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toUpdateRow(Staff $staff): array
    {
        $row = $this->toRow($staff);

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

    /**
     * @throws InvalidValueException When a stored number cannot be parsed.
     */
    private function toPhone(mixed $value): ?PhoneNumber
    {
        $raw = $this->nullableString($value);

        return null === $raw ? null : PhoneNumber::fromInput($raw);
    }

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
            'Staff row',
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
