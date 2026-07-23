<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Customer;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerStatus;
use AutoWashManager\Domain\Customer\CustomerType;
use AutoWashManager\Domain\Customer\Name\BusinessName;
use AutoWashManager\Domain\Customer\Name\CustomerName;
use AutoWashManager\Domain\Customer\Name\PersonName;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PhoneNumber;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Translates between a Customer entity and its database row.
 *
 * Separate from the repository for the same reason as BranchMapper: the
 * repository decides WHICH rows, the mapper decides what a row MEANS, and
 * keeping them apart makes the mapper unit-testable with no database.
 *
 * The polymorphic name is the interesting part. `CustomerName` has two
 * implementations, and reassembling the right one from a flat row is a
 * translation concern that belongs exactly here. The `instanceof` split in
 * toRow() and the type switch in toEntity() are legitimate at this boundary —
 * the domain interface stays clean; only the mapper knows the column layout.
 *
 * `display_name` is stored denormalised (always computed from the name VO) so
 * the list and search queries have one indexed column to sort and match on,
 * regardless of customer type.
 *
 * wpdb returns every column as a string; nothing here assumes a native type
 * survived. Timestamps are stored 'Y-m-d H:i:s' and always read back as UTC.
 */
final class CustomerMapper
{
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException When the row holds values the domain rejects.
     */
    public function toEntity(array $row): Customer
    {
        return Customer::reconstitute(
            id: CustomerId::fromScalar($this->requireScalar($row, 'id')),
            branchId: BranchId::fromScalar($this->requireScalar($row, 'branch_id')),
            name: $this->toName($row),
            phone: PhoneNumber::fromInput((string) ($row['phone'] ?? '')),
            email: EmailAddress::fromNullable($this->nullableString($row['email'] ?? null)),
            status: CustomerStatus::tryFrom((string) ($row['status'] ?? '')) ?? CustomerStatus::Inactive,
            notes: $this->nullableString($row['notes'] ?? null),
            marketingConsent: (bool) (int) ($row['marketing_consent'] ?? 0),
            preferredLanguage: $this->nullableString($row['preferred_language'] ?? null),
            createdAt: $this->toDateTime($row['created_at'] ?? null),
            updatedAt: $this->toDateTime($row['updated_at'] ?? null),
        );
    }

    /**
     * Flattens an entity into column values for insert or update.
     *
     * The id is omitted: generated on insert, and the WHERE clause on update.
     *
     * @return array<string, mixed>
     */
    public function toRow(Customer $customer): array
    {
        $name = $customer->name();

        return [
            'branch_id'          => $customer->branchId()->toInt(),
            'type'               => $customer->type()->value,
            'display_name'       => $name->displayName(),
            'first_name'         => $name instanceof PersonName ? $name->firstName : null,
            'last_name'          => $name instanceof PersonName ? self::emptyToNull($name->lastName) : null,
            'company_name'       => $name instanceof BusinessName ? $name->companyName : null,
            'phone'              => $customer->phone()->e164,
            'email'              => $customer->email()?->value,
            'status'             => $customer->status()->value,
            'notes'              => $customer->notes(),
            'marketing_consent'  => $customer->hasMarketingConsent() ? 1 : 0,
            'preferred_language' => $customer->preferredLanguage(),
            'created_at'         => $customer->createdAt()->format(self::DATETIME_FORMAT),
            'updated_at'         => $customer->updatedAt()->format(self::DATETIME_FORMAT),
        ];
    }

    /**
     * wpdb format specifiers, in the same order as toRow(). A mismatch makes
     * wpdb bind the wrong type, silently storing zero for an integer column.
     *
     * @return list<string>
     */
    public function rowFormats(): array
    {
        return [
            '%d', // branch_id
            '%s', // type
            '%s', // display_name
            '%s', // first_name
            '%s', // last_name
            '%s', // company_name
            '%s', // phone
            '%s', // email
            '%s', // status
            '%s', // notes
            '%d', // marketing_consent
            '%s', // preferred_language
            '%s', // created_at
            '%s', // updated_at
        ];
    }

    /**
     * Update columns: toRow() minus created_at, which never changes after insert.
     *
     * @return array<string, mixed>
     */
    public function toUpdateRow(Customer $customer): array
    {
        $row = $this->toRow($customer);

        unset($row['created_at']);

        return $row;
    }

    /**
     * @return list<string>
     */
    public function updateFormats(): array
    {
        $formats = $this->rowFormats();

        // Remove the created_at specifier, second from the end.
        array_splice($formats, -2, 1);

        return array_values($formats);
    }

    // -----------------------------------------------------------------------

    /**
     * Rebuilds the right CustomerName implementation from the stored type.
     *
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    private function toName(array $row): CustomerName
    {
        $type = CustomerType::tryFrom((string) ($row['type'] ?? '')) ?? CustomerType::Individual;

        if ($type->isBusiness()) {
            return BusinessName::of(
                (string) ($row['company_name'] ?? $row['display_name'] ?? '')
            );
        }

        return PersonName::of(
            (string) ($row['first_name'] ?? $row['display_name'] ?? ''),
            (string) ($this->nullableString($row['last_name'] ?? null) ?? '')
        );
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
     */
    private function requireScalar(array $row, string $column): int|string
    {
        $value = $row[$column] ?? null;

        if (is_int($value) || is_string($value)) {
            return $value;
        }

        throw InvalidValueException::because(
            'Customer row',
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

    private static function emptyToNull(string $value): ?string
    {
        return '' === $value ? null : $value;
    }
}
