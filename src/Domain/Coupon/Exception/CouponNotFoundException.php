<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Coupon\Exception;

use AutoWashManager\Domain\Coupon\CouponId;
use RuntimeException;

/**
 * Raised when a coupon that must exist does not.
 *
 * Thrown by get(), never by find() — the pair states the caller's intent.
 */
final class CouponNotFoundException extends RuntimeException
{
    public static function withId(CouponId $id): self
    {
        return new self(sprintf('No coupon exists with ID %d.', $id->toInt()));
    }
}
