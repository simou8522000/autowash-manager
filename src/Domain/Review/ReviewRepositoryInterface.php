<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Review;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Persistence contract for reviews. Follows the Coupon/WashBay scoping rule.
 *
 * SCOPING:
 *   - find()/get() by ReviewId are UNSCOPED — the surrogate id is globally
 *     unique.
 *   - Every collection query and the branch average are BRANCH-SCOPED.
 *
 * NO delete() (ADR-018): a review is a record of what a customer said and is
 * kept. Moderation, if it ever exists, is a status change, not a deletion.
 */
interface ReviewRepositoryInterface
{
    /**
     * Inserts or updates, then dispatches the entity's recorded events (ADR-010).
     * On insert the generated id is assigned back to the aggregate.
     */
    public function save(Review $review): void;

    /**
     * @throws Exception\ReviewNotFoundException
     */
    public function get(ReviewId $id): Review;

    public function find(ReviewId $id): ?Review;

    /**
     * Every review at a branch, newest first — the admin list.
     *
     * @return PaginatedResult<Review>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult;

    /**
     * The mean rating across all of a branch's reviews, rounded to one decimal
     * place, or 0.0 when the branch has none. This is the dashboard's
     * "average rating" figure.
     */
    public function branchAverageRating(BranchId $branchId): float;
}
