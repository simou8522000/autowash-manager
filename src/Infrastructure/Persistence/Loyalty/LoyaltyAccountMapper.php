<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Loyalty;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Loyalty\LoyaltyAccount;
use AutoWashManager\Domain\Loyalty\LoyaltyAccountId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Translates between a LoyaltyAccount entity and its database row.
 *
 * The flattest kind of mapper: three ids and an integer balance. Points are a
 * plain integer count — not money, never fractional. reconstitute() re-runs no
 * validation; a stored row was validated on the way in.
 *
 * wpdb returns every column as a string; nothing here assumes a native type.
 * Timestamps are 'Y-m-d H:i:s' and always read back as UTC.
 */
final class LoyaltyAccountMapper
{
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    public function toEntity(array $row): LoyaltyAccount
    {
        return LoyaltyAccount::reconstitute(
            id: LoyaltyAccountId::fromScalar($this->requireScalar($row, 'id')),
            branchId: BranchId::fromScalar($this->requireScalar($row, 'branch_id')),
            customerId: CustomerId::fromScalar($this->requireScalar($row, 'customer_id')),
            points: (int) ($row['points'] ?? 0),
            createdAt: $this->toDateTime($row['created_at'] ?? null),
            updatedAt: $this->toDateTime($row['updated_at'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(LoyaltyAccount $account): array
    {
        return [
            'branch_id'   => $account->branchId()->toInt(),
            'customer_id' => $account->customerId()->toInt(),
            'points'      => $account->points(),
            'created_at'  => $account->createdAt()->format(self::DATETIME_FORMAT),
            'updated_at'  => $account->updatedAt()->format(self::DATETIME_FORMAT),
        ];
    }

    /**
     * @return list<string>
     */
    public function rowFormats(): array
    {
        return [
            '%d', // branch_id
            '%d', // customer_id
            '%d', // points
            '%s', // created_at
            '%s', // updated_at
        ];
    }

    /**
     * The update payload omits created_at, which is set once and never moves.
     *
     * @return array<string, mixed>
     */
    public function toUpdateRow(LoyaltyAccount $account): array
    {
        $row = $this->toRow($account);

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
            'Loyalty account row',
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
