<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Coupon;

/**
 * Whether a coupon may currently be redeemed.
 *
 * A SIMPLE TOGGLE, NOT A STATE MACHINE, like every other active/inactive enum
 * here. Inactive means withdrawn — paused or ended by the operator.
 *
 * WHETHER A COUPON IS "expired" IS NOT A STATUS. Expiry is derived from the
 * validity window (starts/ends) against the current time; storing it as a status
 * would need a clock the enum does not have and would go stale the moment the
 * window passes. isValidAt() on the aggregate answers "redeemable now?" by
 * combining this toggle with that window.
 */
enum CouponStatus: string
{
    case Active   = 'active';
    case Inactive = 'inactive';

    public function isActive(): bool
    {
        return self::Active === $this;
    }
}
