<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Coupon\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A coupon has been withdrawn: paused or ended, no longer redeemable. Its record
 * and usage history survive (ADR-018).
 */
final class CouponDeactivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $couponId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'coupon_deactivated';
    }

    public function payload(): array
    {
        return [
            'coupon_id' => $this->couponId,
            'branch_id' => $this->branchId,
        ];
    }
}
