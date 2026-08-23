<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Coupon;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Coupon\Coupon;
use AutoWashManager\Domain\Coupon\CouponId;
use AutoWashManager\Domain\Coupon\CouponStatus;
use AutoWashManager\Domain\Coupon\Discount;
use AutoWashManager\Domain\Coupon\DiscountType;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Translates between a Coupon entity and its database row.
 *
 * The discount is stored as a type column plus an integer value; the validity
 * window as two nullable datetimes (either bound may be open). reconstitute()
 * re-runs no validation — a stored row was validated on the way in.
 *
 * AN UNRECOGNISED STATUS READS AS INACTIVE, and an unrecognised discount type
 * reads as a fixed amount — both fail closed so an unknown value cannot make a
 * coupon silently redeemable at a wrong discount. wpdb returns every column as a
 * string; timestamps are 'Y-m-d H:i:s' and always read back as UTC.
 */
final class CouponMapper
{
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    public function toEntity(array $row): Coupon
    {
        $type = DiscountType::tryFrom((string) ($row['discount_type'] ?? '')) ?? DiscountType::Fixed;

        return Coupon::reconstitute(
            id: CouponId::fromScalar($this->requireScalar($row, 'id')),
            branchId: BranchId::fromScalar($this->requireScalar($row, 'branch_id')),
            code: (string) ($row['code'] ?? ''),
            discount: Discount::reconstitute($type, (int) ($row['discount_value'] ?? 0)),
            startsAt: $this->toNullableDateTime($row['starts_at'] ?? null),
            endsAt: $this->toNullableDateTime($row['ends_at'] ?? null),
            status: CouponStatus::tryFrom((string) ($row['status'] ?? '')) ?? CouponStatus::Inactive,
            timesUsed: (int) ($row['times_used'] ?? 0),
            createdAt: $this->toDateTime($row['created_at'] ?? null),
            updatedAt: $this->toDateTime($row['updated_at'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(Coupon $coupon): array
    {
        return [
            'branch_id'       => $coupon->branchId()->toInt(),
            'code'            => $coupon->code(),
            'code_comparable' => $coupon->comparableCode(),
            'discount_type'   => $coupon->discount()->type->value,
            'discount_value'  => $coupon->discount()->value,
            'starts_at'       => $coupon->startsAt()?->format(self::DATETIME_FORMAT),
            'ends_at'         => $coupon->endsAt()?->format(self::DATETIME_FORMAT),
            'status'          => $coupon->status()->value,
            'times_used'      => $coupon->timesUsed(),
            'created_at'      => $coupon->createdAt()->format(self::DATETIME_FORMAT),
            'updated_at'      => $coupon->updatedAt()->format(self::DATETIME_FORMAT),
        ];
    }

    /**
     * @return list<string>
     */
    public function rowFormats(): array
    {
        return [
            '%d', // branch_id
            '%s', // code
            '%s', // code_comparable
            '%s', // discount_type
            '%d', // discount_value
            '%s', // starts_at
            '%s', // ends_at
            '%s', // status
            '%d', // times_used
            '%s', // created_at
            '%s', // updated_at
        ];
    }

    /**
     * The update payload omits created_at, which is set once and never moves.
     *
     * @return array<string, mixed>
     */
    public function toUpdateRow(Coupon $coupon): array
    {
        $row = $this->toRow($coupon);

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

    private function toNullableDateTime(mixed $value): ?DateTimeImmutable
    {
        $raw = $this->nullableString($value);

        if (null === $raw || '0000-00-00 00:00:00' === $raw) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat(self::DATETIME_FORMAT, $raw, new DateTimeZone('UTC'));

        return false === $parsed ? null : $parsed;
    }

    private function toDateTime(mixed $value): DateTimeImmutable
    {
        $utc    = new DateTimeZone('UTC');
        $parsed = $this->toNullableDateTime($value);

        return $parsed ?? new DateTimeImmutable('now', $utc);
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
            'Coupon row',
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
