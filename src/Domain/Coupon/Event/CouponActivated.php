<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Coupon\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A withdrawn coupon has been made redeemable again.
 */
final class CouponActivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $couponId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'coupon_activated';
    }

    public function payload(): array
    {
        return [
            'coupon_id' => $this->couponId,
            'branch_id' => $this->branchId,
        ];
    }
}
