<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Coupon;

use AutoWashManager\Domain\Shared\AbstractId;

/**
 * Identifier for a coupon.
 *
 * Surrogate identity. The code a customer types is an editable, human-facing
 * marker that can be recycled once a campaign ends, so it is never the key. The
 * numeric id is what a redemption record references.
 */
final readonly class CouponId extends AbstractId
{
    protected static function label(): string
    {
        return 'Coupon ID';
    }
}
