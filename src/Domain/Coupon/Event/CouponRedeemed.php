<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Coupon\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A coupon has been redeemed once. Carries the resulting usage count so a
 * listener enforcing a usage cap, or an analytics accumulator, acts on the
 * fact without re-reading the row.
 */
final class CouponRedeemed extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $couponId,
        public readonly int $branchId,
        public readonly int $timesUsed,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'coupon_redeemed';
    }

    public function payload(): array
    {
        return [
            'coupon_id'  => $this->couponId,
            'branch_id'  => $this->branchId,
            'times_used' => $this->timesUsed,
        ];
    }
}
