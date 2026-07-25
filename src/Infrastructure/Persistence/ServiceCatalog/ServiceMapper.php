<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\ServiceCatalog;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\ServiceCatalog\ServiceStatus;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Translates between a Service entity and its database row.
 *
 * Single table, no child rows, no serializer — the simplest mapper in the
 * project. Deliberately so: a catalogue entry is a flat record, and the ADR-019
 * JSON-blob exception does not apply because every column here IS queried across
 * rows (ordering by display_order, filtering by status, matching on name).
 *
 * MONEY IS REASSEMBLED FROM TWO COLUMNS. `price_minor` carries the integer minor
 * units and `currency` the ISO code, so a stored amount is self-describing. That
 * pairing is what stops 1000 JPY being read as 10.00 — the exponent comes from
 * the Currency, not from an assumption.
 *
 * AN UNRECOGNISED STATUS READS AS INACTIVE. A hand-edited or imported row with a
 * status this version does not know must not become bookable; failing closed
 * keeps an unknown value out of the catalogue rather than into it. Same posture
 * as VehicleMapper.
 *
 * wpdb returns every column as a string; nothing here assumes a native type.
 * Timestamps are 'Y-m-d H:i:s' and always read back as UTC.
 */
final class ServiceMapper
{
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    public function toEntity(array $row): Service
    {
        return Service::reconstitute(
            id: ServiceId::fromScalar($this->requireScalar($row, 'id')),
            branchId: BranchId::fromScalar($this->requireScalar($row, 'branch_id')),
            name: (string) ($row['name'] ?? ''),
            description: $this->nullableString($row['description'] ?? null),
            price: Money::fromMinorUnits(
                (int) ($row['price_minor'] ?? 0),
                Currency::fromCode((string) ($row['currency'] ?? 'USD'))
            ),
            durationMinutes: (int) ($row['duration_minutes'] ?? 0),
            status: ServiceStatus::tryFrom((string) ($row['status'] ?? '')) ?? ServiceStatus::Inactive,
            isPublic: (bool) (int) ($row['is_public'] ?? 0),
            displayOrder: (int) ($row['display_order'] ?? 0),
            createdAt: $this->toDateTime($row['created_at'] ?? null),
            updatedAt: $this->toDateTime($row['updated_at'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(Service $service): array
    {
        return [
            'branch_id'        => $service->branchId()->toInt(),
            'name'             => $service->name(),
            'name_comparable'  => $service->comparableName(),
            'description'      => $service->description(),
            'price_minor'      => $service->price()->minorUnits,
            'currency'         => $service->currency()->code,
            'duration_minutes' => $service->durationMinutes(),
            'status'           => $service->status()->value,
            'is_public'        => $service->isPublic() ? 1 : 0,
            'display_order'    => $service->displayOrder(),
            'created_at'       => $service->createdAt()->format(self::DATETIME_FORMAT),
            'updated_at'       => $service->updatedAt()->format(self::DATETIME_FORMAT),
        ];
    }

    /**
     * wpdb format specifiers, in the same order as toRow(). `description` is %s
     * but nullable — wpdb renders a null value as NULL regardless.
     *
     * @return list<string>
     */
    public function rowFormats(): array
    {
        return [
            '%d', // branch_id
            '%s', // name
            '%s', // name_comparable
            '%s', // description
            '%d', // price_minor
            '%s', // currency
            '%d', // duration_minutes
            '%s', // status
            '%d', // is_public
            '%d', // display_order
            '%s', // created_at
            '%s', // updated_at
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toUpdateRow(Service $service): array
    {
        $row = $this->toRow($service);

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
            'Service row',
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
