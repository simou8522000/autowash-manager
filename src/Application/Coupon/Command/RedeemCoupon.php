<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Coupon\Command;

use AutoWashManager\Domain\Coupon\CouponId;

/**
 * The intent to record one redemption of a coupon.
 */
final readonly class RedeemCoupon
{
    public function __construct(
        public CouponId $couponId,
    ) {
    }
}
