<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Review;

use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Review\Event\ReviewSubmitted;
use AutoWashManager\Domain\Review\Rating;
use AutoWashManager\Domain\Review\Review;
use AutoWashManager\Domain\Review\ReviewId;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Infrastructure\Persistence\Review\ReviewMapper;
use AutoWashManager\Infrastructure\Persistence\Review\WpdbReviewRepository;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;

/**
 * Integration tests for the review repository against a real SQL engine.
 *
 * Covers the round trip (including the nullable booking id and comment), branch
 * scoping of the listing, and the branch average — the one query the repository
 * computes in SQL rather than in PHP, so the AVG behaviour asserted here is the
 * behaviour the dashboard gets.
 *
 * @covers \AutoWashManager\Infrastructure\Persistence\Review\WpdbReviewRepository
 * @covers \AutoWashManager\Infrastructure\Persistence\Review\ReviewMapper
 */
final class WpdbReviewRepositoryIntegrationTest extends IntegrationTestCase
{
    private const BRANCH_A = 1;
    private const BRANCH_B = 2;

    private WpdbReviewRepository $repository;
    private RecordingDispatcher $events;

    protected function setUp(): void
    {
        parent::setUp();

        $this->events     = new RecordingDispatcher();
        $this->repository = new WpdbReviewRepository(
            $this->wpdb,
            new NullLogger(),
            new ReviewMapper(),
            $this->events,
        );
    }

    // ---------------------------------------------------------------------
    // Persistence and hydration
    // ---------------------------------------------------------------------

    public function testAReviewRoundTripsThroughStorage(): void
    {
        $review = Review::submit(
            BranchId::fromInt(self::BRANCH_A),
            CustomerId::fromInt(7),
            Rating::of(5),
            BookingId::fromInt(42),
            'Spotless!',
        );

        $this->repository->save($review);
        $loaded = $this->repository->get($review->requireId());

        $this->assertSame(5, $loaded->rating()->value);
        $this->assertSame(7, $loaded->customerId()->toInt());
        $this->assertSame(42, $loaded->bookingId()?->toInt());
        $this->assertSame('Spotless!', $loaded->comment());
    }

    public function testABookinglessCommentlessReviewStoresNulls(): void
    {
        $review = Review::submit(BranchId::fromInt(self::BRANCH_A), CustomerId::fromInt(1), Rating::of(4));

        $this->repository->save($review);
        $loaded = $this->repository->get($review->requireId());

        $this->assertNull($loaded->bookingId());
        $this->assertNull($loaded->comment());
    }

    public function testSaveAssignsAnIdAndDispatchesTheSubmittedEvent(): void
    {
        $review = Review::submit(BranchId::fromInt(self::BRANCH_A), CustomerId::fromInt(1), Rating::of(5));

        $this->repository->save($review);

        $this->assertTrue($review->isPersisted());
        $this->assertInstanceOf(ReviewSubmitted::class, $this->events->dispatched[0]);
    }

    public function testFindReturnsNullWhenMissing(): void
    {
        $this->assertNull($this->repository->find(ReviewId::fromInt(999)));
    }

    // ---------------------------------------------------------------------
    // Listing — branch scoped, newest first
    // ---------------------------------------------------------------------

    public function testFindAllReturnsOnlyTheBranchesReviewsNewestFirst(): void
    {
        $first  = $this->seed(self::BRANCH_A, 3);
        $second = $this->seed(self::BRANCH_A, 5);
        $this->seed(self::BRANCH_B, 4);

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH_A), Pagination::firstPage());

        $this->assertSame(2, $page->total);
        // id DESC — the most recently inserted comes first.
        $this->assertSame($second, $page->items[0]->requireId()->toInt());
        $this->assertSame($first, $page->items[1]->requireId()->toInt());
    }

    // ---------------------------------------------------------------------
    // Branch average
    // ---------------------------------------------------------------------

    public function testBranchAverageIsTheMeanOfThatBranchesRatings(): void
    {
        $this->seed(self::BRANCH_A, 5);
        $this->seed(self::BRANCH_A, 4);
        $this->seed(self::BRANCH_A, 3);
        $this->seed(self::BRANCH_B, 1);

        $this->assertSame(4.0, $this->repository->branchAverageRating(BranchId::fromInt(self::BRANCH_A)));
        $this->assertSame(1.0, $this->repository->branchAverageRating(BranchId::fromInt(self::BRANCH_B)));
    }

    public function testBranchAverageIsRoundedToOneDecimalPlace(): void
    {
        // (5 + 4 + 4) / 3 = 4.333…
        $this->seed(self::BRANCH_A, 5);
        $this->seed(self::BRANCH_A, 4);
        $this->seed(self::BRANCH_A, 4);

        $this->assertSame(4.3, $this->repository->branchAverageRating(BranchId::fromInt(self::BRANCH_A)));
    }

    public function testBranchAverageIsZeroWithoutReviews(): void
    {
        $this->assertSame(0.0, $this->repository->branchAverageRating(BranchId::fromInt(self::BRANCH_A)));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function seed(int $branch, int $rating, int $customerId = 1): int
    {
        $review = Review::submit(BranchId::fromInt($branch), CustomerId::fromInt($customerId), Rating::of($rating));
        $this->repository->save($review);

        return $review->requireId()->toInt();
    }
}
