<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Booking;

use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Vehicle\VehicleId;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Translates between a Booking aggregate and its database rows.
 *
 * TWO TABLES, ONE AGGREGATE. The parent row carries the booking; the child rows
 * carry its lines. Both are always handled together — there is no way to map a
 * line on its own, because a line has no meaning outside its booking.
 *
 * DERIVED COLUMNS ARE WRITTEN BUT NEVER READ BACK. `duration_minutes`,
 * `total_minor_units` and `currency` exist on the parent row purely so the
 * calendar, list screens and reporting can filter and sum without joining the
 * lines. They are NOT inputs to reconstitution: the aggregate recomputes both
 * values from its (snapshot) lines, which is what keeps the aggregate the single
 * source of truth. If a column ever drifted, the loaded aggregate would still be
 * correct — and the next save would rewrite the column.
 *
 * Only `scheduled_start` is authoritative on read; `scheduled_end` is likewise a
 * query convenience, since end = start + the lines' duration.
 *
 * wpdb returns every column as a string; nothing here assumes a native type.
 * Timestamps are 'Y-m-d H:i:s' and always read back as UTC.
 */
final class BookingMapper
{
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * Rebuilds the aggregate from its parent row and its already-loaded lines.
     *
     * @param array<string, mixed> $row
     * @param list<BookingLine>    $lines
     *
     * @throws InvalidValueException
     */
    public function toEntity(array $row, array $lines): Booking
    {
        return Booking::reconstitute(
            id: BookingId::fromScalar($this->requireScalar($row, 'id')),
            branchId: BranchId::fromScalar($this->requireScalar($row, 'branch_id')),
            customerId: CustomerId::fromScalar($this->requireScalar($row, 'customer_id')),
            vehicleId: VehicleId::fromScalar($this->requireScalar($row, 'vehicle_id')),
            reference: BookingReference::fromString((string) ($row['reference'] ?? '')),
            status: BookingStatus::tryFrom((string) ($row['status'] ?? '')) ?? BookingStatus::Scheduled,
            start: $this->toDateTime($row['scheduled_start'] ?? null),
            notes: $this->nullableString($row['notes'] ?? null),
            lines: $lines,
            createdAt: $this->toDateTime($row['created_at'] ?? null),
            updatedAt: $this->toDateTime($row['updated_at'] ?? null),
        );
    }

    /**
     * Rebuilds a single line from its child row.
     *
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    public function toLine(array $row): BookingLine
    {
        $currency = Currency::fromCode((string) ($row['currency'] ?? 'USD'));

        return BookingLine::create(
            serviceId: (int) ($row['service_id'] ?? 0),
            name: (string) ($row['name_snapshot'] ?? ''),
            unitPrice: Money::fromMinorUnits((int) ($row['unit_price_minor'] ?? 0), $currency),
            durationMinutes: (int) ($row['duration_minutes'] ?? 0),
            quantity: (int) ($row['quantity'] ?? 0),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(Booking $booking): array
    {
        $window = $booking->window();

        return [
            'branch_id'         => $booking->branchId()->toInt(),
            'customer_id'       => $booking->customerId()->toInt(),
            'vehicle_id'        => $booking->vehicleId()->toInt(),
            'reference'         => $booking->reference()->value,
            'status'            => $booking->status()->value,
            'scheduled_start'   => $window->start->format(self::DATETIME_FORMAT),
            'scheduled_end'     => $window->end->format(self::DATETIME_FORMAT),
            'duration_minutes'  => $booking->durationInMinutes(),
            'total_minor_units' => $booking->total()->minorUnits,
            'currency'          => $booking->total()->currency->code,
            'notes'             => $booking->notes(),
            'created_at'        => $booking->createdAt()->format(self::DATETIME_FORMAT),
            'updated_at'        => $booking->updatedAt()->format(self::DATETIME_FORMAT),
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
            '%d', // customer_id
            '%d', // vehicle_id
            '%s', // reference
            '%s', // status
            '%s', // scheduled_start
            '%s', // scheduled_end
            '%d', // duration_minutes
            '%d', // total_minor_units
            '%s', // currency
            '%s', // notes
            '%s', // created_at
            '%s', // updated_at
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toUpdateRow(Booking $booking): array
    {
        $row = $this->toRow($booking);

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

    /**
     * A child row for one line.
     *
     * The line carries `branch_id` as well as `booking_id` (ADR-008: every
     * business table is branch-scoped), and a `position` so the order the
     * operator chose survives a round trip. Position is also what the
     * synchroniser matches on, since a line has no identity of its own.
     *
     * @return array<string, mixed>
     */
    public function lineToRow(int $bookingId, int $branchId, int $position, BookingLine $line): array
    {
        return [
            'booking_id'       => $bookingId,
            'branch_id'        => $branchId,
            'position'         => $position,
            'service_id'       => $line->serviceId(),
            'name_snapshot'    => $line->name(),
            'unit_price_minor' => $line->unitPrice()->minorUnits,
            'currency'         => $line->currency()->code,
            'duration_minutes' => $line->durationMinutes(),
            'quantity'         => $line->quantity(),
        ];
    }

    /**
     * @return list<string>
     */
    public function lineFormats(): array
    {
        return [
            '%d', // booking_id
            '%d', // branch_id
            '%d', // position
            '%d', // service_id
            '%s', // name_snapshot
            '%d', // unit_price_minor
            '%s', // currency
            '%d', // duration_minutes
            '%d', // quantity
        ];
    }

    /**
     * The line columns that may change in place, without the keys that identify
     * the row.
     *
     * @return array<string, mixed>
     */
    public function lineToUpdateRow(BookingLine $line): array
    {
        return [
            'service_id'       => $line->serviceId(),
            'name_snapshot'    => $line->name(),
            'unit_price_minor' => $line->unitPrice()->minorUnits,
            'currency'         => $line->currency()->code,
            'duration_minutes' => $line->durationMinutes(),
            'quantity'         => $line->quantity(),
        ];
    }

    /**
     * @return list<string>
     */
    public function lineUpdateFormats(): array
    {
        return ['%d', '%s', '%d', '%s', '%d', '%d'];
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
            'Booking row',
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
