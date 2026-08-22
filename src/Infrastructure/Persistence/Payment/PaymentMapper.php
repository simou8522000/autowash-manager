<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Payment;

use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Coupon\CouponId;
use AutoWashManager\Domain\Payment\Payment;
use AutoWashManager\Domain\Payment\PaymentId;
use AutoWashManager\Domain\Payment\PaymentMethod;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Translates between a Payment entity and its database row.
 *
 * Money is stored as two columns — integer minor units and the ISO currency code
 * — and rebuilt into one Money value object here (§10.5). The currency lives on
 * the row rather than being re-derived from the branch, so a payment reconciles
 * correctly even after a branch changes currency.
 *
 * AN UNRECOGNISED METHOD READS AS CASH. A hand-edited or imported row with a
 * tender this version does not know falls back to the safest, most common tender
 * rather than throwing on read — the same fail-safe posture the status mappers
 * take. reconstitute() re-runs no validation: a stored row was validated on the
 * way in, and re-checking it on the way out would make a historical row
 * unloadable the day a rule tightens.
 *
 * wpdb returns every column as a string; nothing here assumes a native type.
 * Timestamps are 'Y-m-d H:i:s' and always read back as UTC.
 */
final class PaymentMapper
{
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    public function toEntity(array $row): Payment
    {
        $currency = Currency::fromCode((string) ($row['currency_code'] ?? 'USD'));

        return Payment::reconstitute(
            id: PaymentId::fromScalar($this->requireScalar($row, 'id')),
            branchId: BranchId::fromScalar($this->requireScalar($row, 'branch_id')),
            bookingId: BookingId::fromNullable($this->nullableScalar($row, 'booking_id')),
            couponId: CouponId::fromNullable($this->nullableScalar($row, 'coupon_id')),
            amount: Money::fromMinorUnits((int) ($row['amount_minor_units'] ?? 0), $currency),
            method: PaymentMethod::tryFrom((string) ($row['method'] ?? '')) ?? PaymentMethod::Cash,
            reference: $this->nullableString($row['reference'] ?? null),
            notes: $this->nullableString($row['notes'] ?? null),
            paidAt: $this->toDateTime($row['paid_at'] ?? null),
            createdAt: $this->toDateTime($row['created_at'] ?? null),
            updatedAt: $this->toDateTime($row['updated_at'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(Payment $payment): array
    {
        return [
            'branch_id'          => $payment->branchId()->toInt(),
            'booking_id'         => $payment->bookingId()?->toInt(),
            'coupon_id'          => $payment->couponId()?->toInt(),
            'amount_minor_units' => $payment->amount()->minorUnits,
            'currency_code'      => (string) $payment->amount()->currency,
            'method'             => $payment->method()->value,
            'reference'          => $payment->reference(),
            'notes'              => $payment->notes(),
            'paid_at'            => $payment->paidAt()->format(self::DATETIME_FORMAT),
            'created_at'         => $payment->createdAt()->format(self::DATETIME_FORMAT),
            'updated_at'         => $payment->updatedAt()->format(self::DATETIME_FORMAT),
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
            '%d', // booking_id
            '%d', // coupon_id
            '%d', // amount_minor_units
            '%s', // currency_code
            '%s', // method
            '%s', // reference
            '%s', // notes
            '%s', // paid_at
            '%s', // created_at
            '%s', // updated_at
        ];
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
            'Payment row',
            sprintf('is missing the required column "%s"', $column)
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function nullableScalar(array $row, string $column): int|string|null
    {
        $value = $row[$column] ?? null;

        return is_int($value) || is_string($value) ? $value : null;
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
