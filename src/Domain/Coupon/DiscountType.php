<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Coupon;

/**
 * How a coupon's discount is expressed.
 *
 * A closed set: a percentage off the total, or a fixed amount off. The value's
 * meaning depends on this type — a percentage 1..100, or an amount in the
 * branch's currency minor units — which is why Discount keeps the two together
 * and validates them as a pair.
 */
enum DiscountType: string
{
    case Percentage = 'percentage';
    case Fixed      = 'fixed';
}
