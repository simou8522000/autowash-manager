<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Loyalty\Exception;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use RuntimeException;

/**
 * Raised when a loyalty request violates a rule that spans more than one
 * aggregate — the branch's state, or whether the customer already has an account.
 * Rules the aggregate can enforce alone (positive points, sufficient balance)
 * stay in the Domain and throw InvalidValueException.
 */
final class LoyaltyValidationException extends RuntimeException
{
    public static function branchInactive(BranchId $branchId): self
    {
        return new self(
            sprintf('Branch %d is not active and cannot open loyalty accounts.', $branchId->toInt())
        );
    }

    public static function accountAlreadyExists(BranchId $branchId, CustomerId $customerId): self
    {
        return new self(
            sprintf(
                'Customer %d already has a loyalty account at branch %d.',
                $customerId->toInt(),
                $branchId->toInt()
            )
        );
    }
}
