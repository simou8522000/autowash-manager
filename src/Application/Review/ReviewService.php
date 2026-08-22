<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Review;

use AutoWashManager\Application\Review\Command\SubmitReview;
use AutoWashManager\Application\Review\Exception\ReviewValidationException;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Domain\Review\Review;
use AutoWashManager\Domain\Review\ReviewId;
use AutoWashManager\Domain\Review\ReviewRepositoryInterface;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Application service for a branch's reviews.
 *
 * ORCHESTRATION ONLY, mirroring CouponService. The aggregate is immutable and
 * self-validating (the Rating owns the 1..5 rule, the comment is normalised on
 * construction), so this service adds only the rules that need something the
 * aggregate cannot see:
 *
 * 1. THE BRANCH must exist and be active before a review is recorded.
 * 2. THE CUSTOMER must exist and belong to that branch — a review is attributed
 *    to a real client of the branch, not a stranger or another branch's customer.
 *
 * The booking, when supplied, is carried through as metadata; it is not
 * re-validated here because a review is worth keeping even if the booking it
 * refers to is later corrected, and the attribution the average depends on is the
 * branch, not the booking.
 *
 * Every write runs inside transactional() so recorded events are released only
 * after the commit (ADR-010). Depends only on Domain and Core contracts.
 */
final class ReviewService
{
    public function __construct(
        private readonly ReviewRepositoryInterface $reviews,
        private readonly BranchRepositoryInterface $branches,
        private readonly CustomerRepositoryInterface $customers,
        private readonly TransactionInterface $transactions,
    ) {
    }

    /**
     * Records a review.
     *
     * @throws BranchNotFoundException    When the branch does not exist.
     * @throws ReviewValidationException  When the branch is inactive or the
     *                                    customer is not one of its clients.
     * @throws InvalidValueException      When the aggregate rejects a field.
     */
    public function submit(SubmitReview $command): ReviewId
    {
        $this->assertBranchAcceptsReviews($command->branchId);
        $this->assertCustomerBelongsToBranch($command);

        $review = Review::submit(
            branchId: $command->branchId,
            customerId: $command->customerId,
            rating: $command->rating,
            bookingId: $command->bookingId,
            comment: $command->comment,
        );

        $this->transactions->transactional(function () use ($review): void {
            $this->reviews->save($review);
        });

        return $review->requireId();
    }

    /**
     * A branch's reviews, newest first.
     *
     * @return PaginatedResult<Review>
     */
    public function list(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        return $this->reviews->findAll($branchId, $pagination);
    }

    /**
     * The branch's mean rating (0.0 when it has no reviews) — the dashboard's
     * "average rating" figure.
     */
    public function averageRating(Branch $branch): float
    {
        return $this->reviews->branchAverageRating($branch->requireId());
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * @throws BranchNotFoundException
     * @throws ReviewValidationException
     */
    private function assertBranchAcceptsReviews(BranchId $branchId): void
    {
        if (!$this->branches->get($branchId)->isActive()) {
            throw ReviewValidationException::branchInactive($branchId);
        }
    }

    /**
     * @throws ReviewValidationException
     */
    private function assertCustomerBelongsToBranch(SubmitReview $command): void
    {
        $customer = $this->customers->find($command->customerId);

        if (null === $customer || !$customer->branchId()->equals($command->branchId)) {
            throw ReviewValidationException::customerNotAtBranch($command->customerId, $command->branchId);
        }
    }
}
