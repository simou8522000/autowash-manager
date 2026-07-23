<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Vehicle;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleStatus;
use AutoWashManager\Domain\Vehicle\VehicleType;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Translates between a Vehicle entity and its database row.
 *
 * The plate is stored across TWO columns: `plate_display` (what the operator
 * typed) and `plate_comparable` (normalised, indexed, matched on) — the same
 * denormalisation Customer used for `display_name`. On read, the PlateNumber
 * value object is rebuilt from the display form and recomputes the comparable
 * form identically, so the two never drift.
 *
 * wpdb returns every column as a string; nothing here assumes a native type.
 * Timestamps are 'Y-m-d H:i:s' and always read back as UTC.
 */
final class VehicleMapper
{
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    public function toEntity(array $row): Vehicle
    {
        return Vehicle::reconstitute(
            id: VehicleId::fromScalar($this->requireScalar($row, 'id')),
            branchId: BranchId::fromScalar($this->requireScalar($row, 'branch_id')),
            customerId: CustomerId::fromScalar($this->requireScalar($row, 'customer_id')),
            plate: PlateNumber::fromString((string) ($row['plate_display'] ?? '')),
            type: VehicleType::fromStringOrOther((string) ($row['type'] ?? '')),
            vin: $this->nullableString($row['vin'] ?? null),
            make: $this->nullableString($row['make'] ?? null),
            model: $this->nullableString($row['model'] ?? null),
            modelYear: $this->nullableInt($row['model_year'] ?? null),
            color: $this->nullableString($row['color'] ?? null),
            status: VehicleStatus::tryFrom((string) ($row['status'] ?? '')) ?? VehicleStatus::Inactive,
            notes: $this->nullableString($row['notes'] ?? null),
            createdAt: $this->toDateTime($row['created_at'] ?? null),
            updatedAt: $this->toDateTime($row['updated_at'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(Vehicle $vehicle): array
    {
        return [
            'branch_id'        => $vehicle->branchId()->toInt(),
            'customer_id'      => $vehicle->customerId()->toInt(),
            'plate_display'    => $vehicle->plate()->display(),
            'plate_comparable' => $vehicle->plate()->comparable(),
            'type'             => $vehicle->type()->value,
            'vin'              => $vehicle->vin(),
            'make'             => $vehicle->make(),
            'model'            => $vehicle->model(),
            'model_year'       => $vehicle->modelYear(),
            'color'            => $vehicle->color(),
            'status'           => $vehicle->status()->value,
            'notes'            => $vehicle->notes(),
            'created_at'       => $vehicle->createdAt()->format(self::DATETIME_FORMAT),
            'updated_at'       => $vehicle->updatedAt()->format(self::DATETIME_FORMAT),
        ];
    }

    /**
     * wpdb format specifiers, in the same order as toRow(). model_year is %d but
     * nullable — wpdb renders a null value as NULL regardless of the specifier.
     *
     * @return list<string>
     */
    public function rowFormats(): array
    {
        return [
            '%d', // branch_id
            '%d', // customer_id
            '%s', // plate_display
            '%s', // plate_comparable
            '%s', // type
            '%s', // vin
            '%s', // make
            '%s', // model
            '%d', // model_year
            '%s', // color
            '%s', // status
            '%s', // notes
            '%s', // created_at
            '%s', // updated_at
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toUpdateRow(Vehicle $vehicle): array
    {
        $row = $this->toRow($vehicle);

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
     */
    private function requireScalar(array $row, string $column): int|string
    {
        $value = $row[$column] ?? null;

        if (is_int($value) || is_string($value)) {
            return $value;
        }

        throw InvalidValueException::because(
            'Vehicle row',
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

    private function nullableInt(mixed $value): ?int
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }
}
