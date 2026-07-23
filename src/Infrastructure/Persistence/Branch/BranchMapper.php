<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Branch;

use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchStatus;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Shared\Timezone;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Translates between a Branch entity and its database row.
 *
 * Kept separate from the repository because they answer different questions.
 * The repository decides WHICH rows; the mapper decides what a row MEANS.
 * Separating them keeps the mapper trivially unit-testable with no database at
 * all, which matters because mapping is where the fiddly type conversions live.
 *
 * wpdb returns every column as a string, including integers, booleans and
 * dates. Nothing here may assume a native type has survived the round trip.
 *
 * TIMESTAMPS. Stored as 'Y-m-d H:i:s' with no zone marker, and always UTC. The
 * zone is supplied explicitly on read; omitting it would make PHP apply the
 * server's default timezone and silently shift every timestamp.
 */
final class BranchMapper
{
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private readonly WeeklyScheduleSerializer $scheduleSerializer,
    ) {
    }

    /**
     * Builds an entity from a database row.
     *
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException When the row holds values the domain rejects.
     */
    public function toEntity(array $row): Branch
    {
        return Branch::reconstitute(
            id: BranchId::fromScalar($this->requireScalar($row, 'id')),
            slug: Slug::fromString((string) ($row['slug'] ?? '')),
            name: (string) ($row['name'] ?? ''),
            status: BranchStatus::tryFrom((string) ($row['status'] ?? '')) ?? BranchStatus::Inactive,
            timezone: Timezone::fromString((string) ($row['timezone'] ?? 'UTC')),
            currency: Currency::fromCode((string) ($row['currency'] ?? 'USD')),
            schedule: $this->scheduleSerializer->deserialize($this->nullableString($row['operating_hours'] ?? null)),
            phone: $this->toPhone($row['phone'] ?? null),
            email: EmailAddress::fromNullable($this->nullableString($row['email'] ?? null)),
            addressLines: $this->toAddressLines($row),
            city: $this->nullableString($row['city'] ?? null),
            countryCode: $this->nullableString($row['country_code'] ?? null),
            isDefault: (bool) (int) ($row['is_default'] ?? 0),
            createdAt: $this->toDateTime($row['created_at'] ?? null),
            updatedAt: $this->toDateTime($row['updated_at'] ?? null),
        );
    }

    /**
     * Flattens an entity into column values for insert or update.
     *
     * The identifier is omitted: on insert the database generates it, and on
     * update it is the WHERE clause, not a value to write.
     *
     * @return array<string, mixed>
     */
    public function toRow(Branch $branch): array
    {
        $lines = $branch->addressLines();

        return [
            'slug'            => $branch->slug()->value,
            'name'            => $branch->name(),
            'status'          => $branch->status()->value,
            'timezone'        => $branch->timezone()->identifier,
            'currency'        => $branch->currency()->code,
            'operating_hours' => $this->scheduleSerializer->serialize($branch->schedule()),
            'phone'           => $branch->phone()?->e164,
            'email'           => $branch->email()?->value,
            'address_line_1'  => $lines[0] ?? null,
            'address_line_2'  => $lines[1] ?? null,
            'city'            => $branch->city(),
            'country_code'    => $branch->countryCode(),
            'is_default'      => $branch->isDefault() ? 1 : 0,
            'created_at'      => $branch->createdAt()->format(self::DATETIME_FORMAT),
            'updated_at'      => $branch->updatedAt()->format(self::DATETIME_FORMAT),
        ];
    }

    /**
     * wpdb format specifiers, in the same order as toRow().
     *
     * Must be kept in step with toRow(). A mismatch makes wpdb bind the wrong
     * type, which for an integer column silently stores zero.
     *
     * @return list<string>
     */
    public function rowFormats(): array
    {
        return [
            '%s', // slug
            '%s', // name
            '%s', // status
            '%s', // timezone
            '%s', // currency
            '%s', // operating_hours
            '%s', // phone
            '%s', // email
            '%s', // address_line_1
            '%s', // address_line_2
            '%s', // city
            '%s', // country_code
            '%d', // is_default
            '%s', // created_at
            '%s', // updated_at
        ];
    }

    /**
     * Columns for an update: identical to toRow() minus created_at, which must
     * never change after the row exists.
     *
     * @return array<string, mixed>
     */
    public function toUpdateRow(Branch $branch): array
    {
        $row = $this->toRow($branch);

        unset($row['created_at']);

        return $row;
    }

    /**
     * @return list<string>
     */
    public function updateFormats(): array
    {
        $formats = $this->rowFormats();

        // Drop the created_at specifier, which is second from the end.
        array_splice($formats, -2, 1);

        return array_values($formats);
    }

    // -----------------------------------------------------------------------

    /**
     * A stored phone is already E.164, so it needs no default country.
     *
     * Returns null rather than throwing on a malformed stored value: a bad
     * phone number must not make a branch unloadable and take the whole
     * bookings screen down with it.
     */
    private function toPhone(mixed $value): ?PhoneNumber
    {
        $raw = $this->nullableString($value);

        if (null === $raw) {
            return null;
        }

        try {
            return PhoneNumber::fromInput($raw);
        } catch (InvalidValueException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<string>
     */
    private function toAddressLines(array $row): array
    {
        $lines = [];

        foreach (['address_line_1', 'address_line_2'] as $column) {
            $line = $this->nullableString($row[$column] ?? null);

            if (null !== $line) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * Parses a stored timestamp as UTC.
     *
     * The explicit DateTimeZone is essential: without it PHP applies the
     * server's default timezone, so the same row read on two differently
     * configured servers yields two different instants.
     */
    private function toDateTime(mixed $value): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        $raw = $this->nullableString($value);

        if (null === $raw) {
            return new DateTimeImmutable('now', $utc);
        }

        $parsed = DateTimeImmutable::createFromFormat(self::DATETIME_FORMAT, $raw, $utc);

        if (false === $parsed) {
            return new DateTimeImmutable('now', $utc);
        }

        return $parsed;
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
            'Branch row',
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
