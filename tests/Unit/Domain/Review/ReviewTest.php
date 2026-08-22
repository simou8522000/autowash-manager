<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Review;

use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Review\Event\ReviewSubmitted;
use AutoWashManager\Domain\Review\Rating;
use AutoWashManager\Domain\Review\Review;
use AutoWashManager\Domain\Review\ReviewId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use PHPUnit\Framework\TestCase;

/**
 * Submission, the rating range, comment normalisation, and the id lifecycle.
 *
 * @covers \AutoWashManager\Domain\Review\Review
 * @covers \AutoWashManager\Domain\Review\Rating
 */
final class ReviewTest extends TestCase
{
    public function testSubmittingRecordsTheRatingAndAnEvent(): void
    {
        $review = Review::submit(
            BranchId::fromInt(1),
            CustomerId::fromInt(7),
            Rating::of(5),
            BookingId::fromInt(42),
            'Spotless, thank you!',
        );

        $this->assertSame(5, $review->rating()->value);
        $this->assertSame(7, $review->customerId()->toInt());
        $this->assertSame(42, $review->bookingId()?->toInt());
        $this->assertSame('Spotless, thank you!', $review->comment());

        $events = $review->releaseEvents();
        $this->assertInstanceOf(ReviewSubmitted::class, $events[0]);
        $this->assertSame(5, $events[0]->rating);
    }

    public function testARatingBelowOneOrAboveFiveIsRejected(): void
    {
        $this->assertSame(1, Rating::of(1)->value);
        $this->assertSame(5, Rating::of(5)->value);

        $this->expectException(InvalidValueException::class);
        Rating::of(6);
    }

    public function testAZeroRatingIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        Rating::of(0);
    }

    public function testReconstituteClampsAStoredRatingRatherThanThrowing(): void
    {
        $this->assertSame(5, Rating::reconstitute(9)->value);
        $this->assertSame(1, Rating::reconstitute(0)->value);
    }

    public function testABlankCommentIsStoredAsNull(): void
    {
        $review = Review::submit(BranchId::fromInt(1), CustomerId::fromInt(1), Rating::of(4), null, '   ');

        $this->assertNull($review->comment());
    }

    public function testTheCommentIsTrimmedAndLengthCapped(): void
    {
        $review = Review::submit(
            BranchId::fromInt(1),
            CustomerId::fromInt(1),
            Rating::of(3),
            null,
            '  ' . str_repeat('a', 2000) . '  ',
        );

        $this->assertNotNull($review->comment());
        $this->assertSame(1000, mb_strlen((string) $review->comment()));
    }

    public function testABookinglessReviewIsAllowed(): void
    {
        $review = Review::submit(BranchId::fromInt(1), CustomerId::fromInt(1), Rating::of(4));

        $this->assertNull($review->bookingId());
        $this->assertNull($review->comment());
    }

    public function testRequireIdThrowsBeforePersistenceAndReturnsAfter(): void
    {
        $review = Review::submit(BranchId::fromInt(1), CustomerId::fromInt(1), Rating::of(5));

        $this->assertFalse($review->isPersisted());

        $review->assignId(ReviewId::fromInt(3));

        $this->assertTrue($review->isPersisted());
        $this->assertSame(3, $review->requireId()->toInt());
    }

    public function testAnIdCannotBeReassigned(): void
    {
        $review = Review::submit(BranchId::fromInt(1), CustomerId::fromInt(1), Rating::of(5));
        $review->assignId(ReviewId::fromInt(1));

        $this->expectException(InvalidValueException::class);
        $review->assignId(ReviewId::fromInt(2));
    }

    public function testAssigningTheIdBackfillsThePlaceholderInTheRecordedEvent(): void
    {
        $review = Review::submit(BranchId::fromInt(1), CustomerId::fromInt(1), Rating::of(5));
        $review->assignId(ReviewId::fromInt(99));

        $event = $review->releaseEvents()[0];
        $this->assertInstanceOf(ReviewSubmitted::class, $event);
        $this->assertSame(99, $event->reviewId);
    }
}
