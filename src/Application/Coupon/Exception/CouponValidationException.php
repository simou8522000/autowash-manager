<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Coupon\Exception;

use AutoWashManager\Domain\Branch\BranchId;
use RuntimeException;

/**
 * Raised when a coupon request violates a rule that spans more than one aggregate
 * — the branch's state, or the other coupons at that branch. Rules the aggregate
 * can enforce alone (code not empty, valid window, redeemable-now) stay in the
 * Domain and throw InvalidValueException.
 */
final class CouponValidationException extends RuntimeException
{
    public static function branchInactive(BranchId $branchId): self
    {
        return new self(
            sprintf('Branch %d is not active and cannot issue coupons.', $branchId->toInt())
        );
    }

    public static function duplicateActiveCode(BranchId $branchId, string $code): self
    {
        return new self(
            sprintf(
                'An active coupon with code "%s" already exists at branch %d. '
                . 'Withdraw it first, or choose another code.',
                $code,
                $branchId->toInt()
            )
        );
    }
}
