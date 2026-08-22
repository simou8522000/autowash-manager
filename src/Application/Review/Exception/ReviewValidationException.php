<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Review\Exception;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use RuntimeException;

/**
 * Raised when a review request violates a rule that spans more than one aggregate
 * — the branch's state, or the customer's membership of it. The 1..5 rating rule
 * stays in the Domain (Rating) and throws InvalidValueException.
 */
final class ReviewValidationException extends RuntimeException
{
    public static function branchInactive(BranchId $branchId): self
    {
        return new self(
            sprintf('Branch %d is not active and cannot accept reviews.', $branchId->toInt())
        );
    }

    public static function customerNotAtBranch(CustomerId $customerId, BranchId $branchId): self
    {
        return new self(
            sprintf(
                'Customer %d does not belong to branch %d and cannot leave a review there.',
                $customerId->toInt(),
                $branchId->toInt()
            )
        );
    }
}
