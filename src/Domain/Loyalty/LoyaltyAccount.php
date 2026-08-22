<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Loyalty;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Loyalty\Event\LoyaltyAccountOpened;
use AutoWashManager\Domain\Loyalty\Event\PointsEarned;
use AutoWashManager\Domain\Loyalty\Event\PointsRedeemed;
use AutoWashManager\Domain\Shared\Aggregate\AggregateRoot;
use AutoWashManager\Domain\Shared\Aggregate\HasTimestamps;
use AutoWashManager\Domain\Shared\Aggregate\RecordsDomainEvents;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A customer's loyalty points balance at a branch. Aggregate root.
 *
 * ONE ACCOUNT PER CUSTOMER PER BRANCH. The account references its customer by id
 * and its branch by id; both are fixed for the account's life. That there is not
 * already an account for the customer is a cross-aggregate rule the application
 * layer checks (the aggregate cannot load its siblings), the same seam the
 * duplicate-name rules use.
 *
 * THE BALANCE IS THE AGGREGATE'S ONE INVARIANT: it is a non-negative integer that
 * moves only through earn() and redeem(). There is no setter that assigns an
 * arbitrary balance, and redeem() refuses to spend more than is held — an
 * overdrawn loyalty balance is meaningless. Points are whole units, never money
 * and never fractional.
 *
 * WHAT IS DELIBERATELY ABSENT. Earn/redeem RATES (€1 = 1 point, 500 points = €10)
 * are branch configuration, not account state — a listener or the settings own
 * them, and baking them in here would freeze one branch's scheme onto every
 * account. Tiers, expiry windows and punch-cards are each their own future model
 * with a lifecycle this balance cannot express, so none is anticipated here.
 *
 * Events are recorded, not dispatched; the repository releases them only after a
 * successful commit (ADR-010).
 */
final class LoyaltyAccount implements AggregateRoot
{
    use RecordsDomainEvents;
    use HasTimestamps;

    private function __construct(
        private ?LoyaltyAccountId $id,
        private readonly BranchId $branchId,
        private readonly CustomerId $customerId,
        private int $points,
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
     * Opens an account for a customer with a zero balance. Records
     * LoyaltyAccountOpened.
     */
    public static function open(
        BranchId $branchId,
        CustomerId $customerId,
        ?DateTimeImmutable $now = null,
    ): self {
        $timestamp = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));

        $account = new self(
            id: null,
            branchId: $branchId,
            customerId: $customerId,
            points: 0,
            createdAt: $timestamp,
            updatedAt: $timestamp,
        );

        $account->recordThat(new LoyaltyAccountOpened(
            loyaltyAccountId: 0,
            branchId: $branchId->toInt(),
            customerId: $customerId->toInt(),
        ));

        return $account;
    }

    /**
     * Rebuilds an account from storage. Records no events.
     *
     * @internal Repository mapper only.
     */
    public static function reconstitute(
        LoyaltyAccountId $id,
        BranchId $branchId,
        CustomerId $customerId,
        int $points,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            branchId: $branchId,
            customerId: $customerId,
            points: max(0, $points),
            createdAt: self::toUtc($createdAt),
            updatedAt: self::toUtc($updatedAt),
        );
    }

    // -----------------------------------------------------------------------
    // Identity
    // -----------------------------------------------------------------------

    public function id(): ?LoyaltyAccountId
    {
        return $this->id;
    }

    /**
     * @throws InvalidValueException When not yet persisted.
     */
    public function requireId(): LoyaltyAccountId
    {
        if (null === $this->id) {
            throw InvalidValueException::because('Loyalty account', 'has not been persisted yet and has no identifier');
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
    public function assignId(LoyaltyAccountId $id): void
    {
        if (null !== $this->id) {
            throw InvalidValueException::because(
                'Loyalty account',
                'already has an identifier and cannot be reassigned'
            );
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

    public function customerId(): CustomerId
    {
        return $this->customerId;
    }

    public function points(): int
    {
        return $this->points;
    }

    // -----------------------------------------------------------------------
    // Behaviour
    // -----------------------------------------------------------------------

    /**
     * Credits points. Records PointsEarned.
     *
     * @throws InvalidValueException When the amount is not positive.
     */
    public function earn(int $points, ?DateTimeImmutable $now = null): void
    {
        $this->assertPositive($points);

        $this->points += $points;
        $this->touch($now);

        $this->recordThat(new PointsEarned(
            loyaltyAccountId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
            points: $points,
            balance: $this->points,
        ));
    }

    /**
     * Redeems points. Records PointsRedeemed.
     *
     * @throws InvalidValueException When the amount is not positive or exceeds the
     *                               balance.
     */
    public function redeem(int $points, ?DateTimeImmutable $now = null): void
    {
        $this->assertPositive($points);

        if ($points > $this->points) {
            throw InvalidValueException::because(
                'Loyalty redemption',
                sprintf('exceeds the available balance of %d', $this->points),
                (string) $points
            );
        }

        $this->points -= $points;
        $this->touch($now);

        $this->recordThat(new PointsRedeemed(
            loyaltyAccountId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
            points: $points,
            balance: $this->points,
        ));
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * @throws InvalidValueException
     */
    private function assertPositive(int $points): void
    {
        if ($points <= 0) {
            throw InvalidValueException::because(
                'Loyalty points',
                'must be a positive amount',
                (string) $points
            );
        }
    }
}
