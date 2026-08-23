<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Coupon;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Coupon\Event\CouponActivated;
use AutoWashManager\Domain\Coupon\Event\CouponCreated;
use AutoWashManager\Domain\Coupon\Event\CouponDeactivated;
use AutoWashManager\Domain\Coupon\Event\CouponRedeemed;
use AutoWashManager\Domain\Shared\Aggregate\AggregateRoot;
use AutoWashManager\Domain\Shared\Aggregate\HasTimestamps;
use AutoWashManager\Domain\Shared\Aggregate\RecordsDomainEvents;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A discount code a branch issues. Aggregate root.
 *
 * WHAT IT OWNS: a code, the discount it grants, an optional validity window, a
 * redeemable/withdrawn toggle, and how many times it has been redeemed. Nothing
 * else.
 *
 * THE CODE IS UPPER-CASED AND UNIQUE AMONG ACTIVE COUPONS at a branch — a
 * customer types "SUMMER20" without caring about case, and two live coupons
 * sharing a code make the discount ambiguous. Normalisation happens here;
 * uniqueness is enforced in the application layer via activeCodeExists(), the
 * same seam the service/bay/inventory names use, because the aggregate cannot see
 * its siblings. A withdrawn coupon keeps its code and neither blocks nor answers
 * the check, so a code can be reused for a new campaign.
 *
 * VALIDITY IS A WINDOW, NOT A STATUS. starts/ends bound when the code works;
 * whether it is "expired" is derived from them against the clock (isValidAt),
 * never stored. Either bound may be null for an open-ended campaign.
 *
 * USAGE IS A MONOTONIC COUNTER moved only by recordRedemption(); there is no
 * setter that assigns it. A usage CAP (max redemptions) and per-customer limits
 * are real future needs but each their own model, so neither is anticipated in
 * these fields.
 *
 * DISCOUNT VALUE IS INTEGER (a percentage, or minor units), never a float; the
 * fixed-amount currency is the branch's. BRANCH IS IMMUTABLE; a withdrawn coupon
 * is deactivated, never deleted (ADR-018). Events are recorded, not dispatched
 * (ADR-010).
 */
final class Coupon implements AggregateRoot
{
    use RecordsDomainEvents;
    use HasTimestamps;

    private const MAX_CODE_LENGTH = 40;

    private function __construct(
        private ?CouponId $id,
        private readonly BranchId $branchId,
        private string $code,
        private readonly Discount $discount,
        private readonly ?DateTimeImmutable $startsAt,
        private readonly ?DateTimeImmutable $endsAt,
        private CouponStatus $status,
        private int $timesUsed,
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
     * Creates a coupon. Records CouponCreated.
     *
     * @throws InvalidValueException When the code is empty or the window ends
     *                               before it starts.
     */
    public static function create(
        BranchId $branchId,
        string $code,
        Discount $discount,
        ?DateTimeImmutable $startsAt = null,
        ?DateTimeImmutable $endsAt = null,
        ?DateTimeImmutable $now = null,
    ): self {
        $start = null !== $startsAt ? self::toUtc($startsAt) : null;
        $end   = null !== $endsAt ? self::toUtc($endsAt) : null;

        if (null !== $start && null !== $end && $end <= $start) {
            throw InvalidValueException::because('Coupon validity', 'must end after it starts');
        }

        $timestamp = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));

        $coupon = new self(
            id: null,
            branchId: $branchId,
            code: self::normaliseCode($code),
            discount: $discount,
            startsAt: $start,
            endsAt: $end,
            status: CouponStatus::Active,
            timesUsed: 0,
            createdAt: $timestamp,
            updatedAt: $timestamp,
        );

        $coupon->recordThat(new CouponCreated(
            couponId: 0,
            branchId: $branchId->toInt(),
        ));

        return $coupon;
    }

    /**
     * Rebuilds a coupon from storage. Records no events.
     *
     * @internal Repository mapper only.
     */
    public static function reconstitute(
        CouponId $id,
        BranchId $branchId,
        string $code,
        Discount $discount,
        ?DateTimeImmutable $startsAt,
        ?DateTimeImmutable $endsAt,
        CouponStatus $status,
        int $timesUsed,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            branchId: $branchId,
            code: $code,
            discount: $discount,
            startsAt: null !== $startsAt ? self::toUtc($startsAt) : null,
            endsAt: null !== $endsAt ? self::toUtc($endsAt) : null,
            status: $status,
            timesUsed: max(0, $timesUsed),
            createdAt: self::toUtc($createdAt),
            updatedAt: self::toUtc($updatedAt),
        );
    }

    // -----------------------------------------------------------------------
    // Identity
    // -----------------------------------------------------------------------

    public function id(): ?CouponId
    {
        return $this->id;
    }

    /**
     * @throws InvalidValueException When not yet persisted.
     */
    public function requireId(): CouponId
    {
        if (null === $this->id) {
            throw InvalidValueException::because('Coupon', 'has not been persisted yet and has no identifier');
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
    public function assignId(CouponId $id): void
    {
        if (null !== $this->id) {
            throw InvalidValueException::because('Coupon', 'already has an identifier and cannot be reassigned');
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

    public function code(): string
    {
        return $this->code;
    }

    /**
     * The form the duplicate-code rule matches on — the code is already stored
     * upper-cased, so this is the code itself. Kept as a named accessor so the
     * repository's indexed column has one source.
     */
    public function comparableCode(): string
    {
        return $this->code;
    }

    public function discount(): Discount
    {
        return $this->discount;
    }

    public function startsAt(): ?DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function endsAt(): ?DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function status(): CouponStatus
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    public function timesUsed(): int
    {
        return $this->timesUsed;
    }

    /**
     * Whether the coupon may be redeemed at the given moment: active and within
     * its validity window.
     */
    public function isValidAt(DateTimeImmutable $moment): bool
    {
        if (!$this->status->isActive()) {
            return false;
        }

        $utc = $moment->setTimezone(new DateTimeZone('UTC'));

        if (null !== $this->startsAt && $utc < $this->startsAt) {
            return false;
        }

        if (null !== $this->endsAt && $utc >= $this->endsAt) {
            return false;
        }

        return true;
    }

    // -----------------------------------------------------------------------
    // Behaviour
    // -----------------------------------------------------------------------

    /**
     * Records one redemption, incrementing the usage counter.
     *
     * @throws InvalidValueException When the coupon is not redeemable now.
     */
    public function recordRedemption(?DateTimeImmutable $now = null): void
    {
        $moment = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));

        if (!$this->isValidAt($moment)) {
            throw InvalidValueException::because('Coupon', 'is not redeemable at this time', $this->code);
        }

        ++$this->timesUsed;
        $this->touch($now);

        $this->recordThat(new CouponRedeemed(
            couponId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
            timesUsed: $this->timesUsed,
        ));
    }

    public function activate(?DateTimeImmutable $now = null): void
    {
        if ($this->status->isActive()) {
            return;
        }

        $this->status = CouponStatus::Active;
        $this->touch($now);

        $this->recordThat(new CouponActivated(
            couponId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
        ));
    }

    public function deactivate(?DateTimeImmutable $now = null): void
    {
        if (!$this->status->isActive()) {
            return;
        }

        $this->status = CouponStatus::Inactive;
        $this->touch($now);

        $this->recordThat(new CouponDeactivated(
            couponId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
        ));
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * @throws InvalidValueException
     */
    private static function normaliseCode(string $code): string
    {
        $trimmed = strtoupper(trim(preg_replace('/\s+/u', '', $code) ?? ''));

        if ('' === $trimmed) {
            throw InvalidValueException::because('Coupon code', 'must not be empty');
        }

        return mb_substr($trimmed, 0, self::MAX_CODE_LENGTH);
    }
}
