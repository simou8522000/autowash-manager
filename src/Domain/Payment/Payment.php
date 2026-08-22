<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Payment;

use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Coupon\CouponId;
use AutoWashManager\Domain\Payment\Event\PaymentRecorded;
use AutoWashManager\Domain\Shared\Aggregate\AggregateRoot;
use AutoWashManager\Domain\Shared\Aggregate\HasTimestamps;
use AutoWashManager\Domain\Shared\Aggregate\RecordsDomainEvents;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Money taken for work at a branch, optionally against a booking. Aggregate root.
 *
 * AN IMMUTABLE FACT, NOT A LIFECYCLE. Once recorded, a payment does not change:
 * it has no active/inactive flag and no state machine, because "money changed
 * hands at this moment by this tender" is a historical event, not an entity that
 * evolves. A mistaken payment is corrected by recording a reversing entry, never
 * by editing this row — the same reason bookings are cancelled rather than
 * deleted (ADR-018). That is why this aggregate exposes no mutators at all.
 *
 * MONEY IS Money. The amount is a Money value object (integer minor units plus a
 * currency), never a float — §10.5. The currency travels on the payment rather
 * than being re-derived from the branch at read time, so a payment reconciles
 * correctly even if the branch's currency is ever changed afterwards.
 *
 * BOOKING IS OPTIONAL. A walk-in can pay for work that was never booked, so
 * bookingId is nullable. When present it is a logical link, not a foreign key
 * (consistent with every other table here); the payment does not load or mutate
 * the booking.
 *
 * COUPON IS OPTIONAL, and is attribution only. When a discount code was applied
 * to the transaction, the coupon's id is recorded so a coupon's revenue — the
 * money taken on transactions that used it — can be summed. Like the booking it
 * is a logical link the payment never loads, and it does not affect the amount
 * (the amount is whatever was taken, already net of any discount).
 *
 * BRANCH AND AMOUNT ARE IMMUTABLE. Both are fixed at the moment money is taken
 * and there is no method to move a payment between branches or restate its value.
 *
 * Events are recorded, not dispatched; the repository releases them only after a
 * successful commit (ADR-010).
 */
final class Payment implements AggregateRoot
{
    use RecordsDomainEvents;
    use HasTimestamps;

    private const MAX_REFERENCE_LENGTH = 100;
    private const MAX_NOTES_LENGTH     = 500;

    private function __construct(
        private ?PaymentId $id,
        private readonly BranchId $branchId,
        private readonly ?BookingId $bookingId,
        private readonly ?CouponId $couponId,
        private readonly Money $amount,
        private readonly PaymentMethod $method,
        private readonly ?string $reference,
        private readonly ?string $notes,
        private readonly DateTimeImmutable $paidAt,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ) {
        $this->createdAt = $createdAt;
        $this->updatedAt = $updatedAt;
    }

    // -----------------------------------------------------------------------
    // Construction
    // -----------------------------------------------------------------------

    /**
     * Records money taken. Records PaymentRecorded.
     *
     * @throws InvalidValueException When the amount is not positive.
     */
    public static function record(
        BranchId $branchId,
        Money $amount,
        PaymentMethod $method,
        ?BookingId $bookingId = null,
        ?CouponId $couponId = null,
        ?string $reference = null,
        ?string $notes = null,
        ?DateTimeImmutable $paidAt = null,
        ?DateTimeImmutable $now = null,
    ): self {
        if (!$amount->isPositive()) {
            throw InvalidValueException::because(
                'Payment amount',
                'must be positive',
                $amount->toDecimalString()
            );
        }

        $timestamp = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));

        $payment = new self(
            id: null,
            branchId: $branchId,
            bookingId: $bookingId,
            couponId: $couponId,
            amount: $amount,
            method: $method,
            reference: self::clean($reference, self::MAX_REFERENCE_LENGTH),
            notes: self::clean($notes, self::MAX_NOTES_LENGTH),
            paidAt: self::toUtc($paidAt ?? $timestamp),
            createdAt: $timestamp,
            updatedAt: $timestamp,
        );

        $payment->recordThat(new PaymentRecorded(
            paymentId: 0,
            branchId: $branchId->toInt(),
            bookingId: $bookingId?->toInt(),
            amountMinorUnits: $amount->minorUnits,
            currencyCode: (string) $amount->currency,
            method: $method->value,
        ));

        return $payment;
    }

    /**
     * Rebuilds a payment from storage. Records no events.
     *
     * @internal Repository mapper only.
     */
    public static function reconstitute(
        PaymentId $id,
        BranchId $branchId,
        ?BookingId $bookingId,
        ?CouponId $couponId,
        Money $amount,
        PaymentMethod $method,
        ?string $reference,
        ?string $notes,
        DateTimeImmutable $paidAt,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            branchId: $branchId,
            bookingId: $bookingId,
            couponId: $couponId,
            amount: $amount,
            method: $method,
            reference: $reference,
            notes: $notes,
            paidAt: self::toUtc($paidAt),
            createdAt: self::toUtc($createdAt),
            updatedAt: self::toUtc($updatedAt),
        );
    }

    // -----------------------------------------------------------------------
    // Identity
    // -----------------------------------------------------------------------

    public function id(): ?PaymentId
    {
        return $this->id;
    }

    /**
     * @throws InvalidValueException When not yet persisted.
     */
    public function requireId(): PaymentId
    {
        if (null === $this->id) {
            throw InvalidValueException::because('Payment', 'has not been persisted yet and has no identifier');
        }

        return $this->id;
    }

    public function isPersisted(): bool
    {
        return null !== $this->id;
    }

    /**
     * @throws InvalidValueException When already assigned.
     *
     * @internal Repository only, immediately after INSERT.
     */
    public function assignId(PaymentId $id): void
    {
        if (null !== $this->id) {
            throw InvalidValueException::because('Payment', 'already has an identifier and cannot be reassigned');
        }

        $this->id = $id;
        $this->backfillAggregateId($id->toInt());
    }

    // -----------------------------------------------------------------------
    // Accessors
    // -----------------------------------------------------------------------

    public function branchId(): BranchId
    {
        return $this->branchId;
    }

    public function bookingId(): ?BookingId
    {
        return $this->bookingId;
    }

    public function couponId(): ?CouponId
    {
        return $this->couponId;
    }

    public function amount(): Money
    {
        return $this->amount;
    }

    public function method(): PaymentMethod
    {
        return $this->method;
    }

    public function reference(): ?string
    {
        return $this->reference;
    }

    public function notes(): ?string
    {
        return $this->notes;
    }

    public function paidAt(): DateTimeImmutable
    {
        return $this->paidAt;
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    private static function clean(?string $value, int $maxLength): ?string
    {
        if (null === $value) {
            return null;
        }

        $trimmed = trim($value);

        if ('' === $trimmed) {
            return null;
        }

        return mb_substr($trimmed, 0, $maxLength);
    }
}
