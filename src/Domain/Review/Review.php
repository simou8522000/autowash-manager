<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Review;

use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Review\Event\ReviewSubmitted;
use AutoWashManager\Domain\Shared\Aggregate\AggregateRoot;
use AutoWashManager\Domain\Shared\Aggregate\HasTimestamps;
use AutoWashManager\Domain\Shared\Aggregate\RecordsDomainEvents;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A customer's rating of a wash, with an optional written comment. Aggregate
 * root.
 *
 * WHAT IT OWNS: the branch it belongs to, the customer who left it, the booking
 * it followed (optional — a walk-in can still be asked), a 1..5 Rating, and an
 * optional comment. Nothing else.
 *
 * IT IS IMMUTABLE ONCE SUBMITTED. A review is a record of what someone said at a
 * moment; there is no rename(), no re-rate(). Correcting a review means leaving
 * another one, exactly as in the world it models. That is why the aggregate has
 * a single factory and no mutators — the only lifecycle event is
 * ReviewSubmitted.
 *
 * THE RATING IS A VALUE OBJECT (1..5), so an out-of-range score cannot exist.
 * The comment is optional, trimmed and length-capped; an empty comment is stored
 * as null so "no comment" and "blank comment" are the same thing.
 *
 * CROSS-AGGREGATE RULES LIVE ABOVE IT. That the customer exists and belongs to
 * the branch — and that the branch is active — are things the aggregate cannot
 * see, so ReviewService checks them, the same seam every other module uses.
 *
 * Events are recorded, not dispatched; the repository releases them only after a
 * successful commit (ADR-010).
 */
final class Review implements AggregateRoot
{
    use RecordsDomainEvents;
    use HasTimestamps;

    private const MAX_COMMENT_LENGTH = 1000;

    private function __construct(
        private ?ReviewId $id,
        private readonly BranchId $branchId,
        private readonly CustomerId $customerId,
        private readonly ?BookingId $bookingId,
        private readonly Rating $rating,
        private readonly ?string $comment,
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
     * Records a review. Records ReviewSubmitted.
     */
    public static function submit(
        BranchId $branchId,
        CustomerId $customerId,
        Rating $rating,
        ?BookingId $bookingId = null,
        ?string $comment = null,
        ?DateTimeImmutable $now = null,
    ): self {
        $timestamp = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));

        $review = new self(
            id: null,
            branchId: $branchId,
            customerId: $customerId,
            bookingId: $bookingId,
            rating: $rating,
            comment: self::normaliseComment($comment),
            createdAt: $timestamp,
            updatedAt: $timestamp,
        );

        $review->recordThat(new ReviewSubmitted(
            reviewId: 0,
            branchId: $branchId->toInt(),
            rating: $rating->value,
        ));

        return $review;
    }

    /**
     * Rebuilds a review from storage. Records no events.
     *
     * @internal Repository mapper only.
     */
    public static function reconstitute(
        ReviewId $id,
        BranchId $branchId,
        CustomerId $customerId,
        ?BookingId $bookingId,
        Rating $rating,
        ?string $comment,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            branchId: $branchId,
            customerId: $customerId,
            bookingId: $bookingId,
            rating: $rating,
            comment: $comment,
            createdAt: self::toUtc($createdAt),
            updatedAt: self::toUtc($updatedAt),
        );
    }

    // -----------------------------------------------------------------------
    // Identity
    // -----------------------------------------------------------------------

    public function id(): ?ReviewId
    {
        return $this->id;
    }

    /**
     * @throws InvalidValueException When not yet persisted.
     */
    public function requireId(): ReviewId
    {
        if (null === $this->id) {
            throw InvalidValueException::because('Review', 'has not been persisted yet and has no identifier');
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
    public function assignId(ReviewId $id): void
    {
        if (null !== $this->id) {
            throw InvalidValueException::because('Review', 'already has an identifier and cannot be reassigned');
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

    public function bookingId(): ?BookingId
    {
        return $this->bookingId;
    }

    public function rating(): Rating
    {
        return $this->rating;
    }

    public function comment(): ?string
    {
        return $this->comment;
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    private static function normaliseComment(?string $comment): ?string
    {
        if (null === $comment) {
            return null;
        }

        $trimmed = trim($comment);

        if ('' === $trimmed) {
            return null;
        }

        return mb_substr($trimmed, 0, self::MAX_COMMENT_LENGTH);
    }
}
