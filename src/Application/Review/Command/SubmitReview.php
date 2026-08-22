<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Review\Command;

use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Review\Rating;

/**
 * The intent to record a customer's review at a branch.
 *
 * Carries Domain value objects, not raw strings: the rating is already a
 * validated Rating (1..5) by the time a command exists — the boundary that turns
 * untrusted input into values sits above this. The booking is optional because a
 * walk-in with no booking can still be asked for a rating.
 */
final readonly class SubmitReview
{
    public function __construct(
        public BranchId $branchId,
        public CustomerId $customerId,
        public Rating $rating,
        public ?BookingId $bookingId = null,
        public ?string $comment = null,
    ) {
    }
}
