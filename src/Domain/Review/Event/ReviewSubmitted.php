<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Review\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A customer has left a review at a branch.
 *
 * Identifiers and the rating only — enough for a listener to react (thank the
 * customer, flag a one-star for follow-up) without carrying the comment text
 * through the event log. Recorded at submit() with a zero id; the repository
 * rewrites it in assignId() once the row exists.
 */
final class ReviewSubmitted extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $reviewId,
        public readonly int $branchId,
        public readonly int $rating,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'review_submitted';
    }

    public function payload(): array
    {
        return [
            'review_id' => $this->reviewId,
            'branch_id' => $this->branchId,
            'rating'    => $this->rating,
        ];
    }
}
