<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Coupon\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A coupon has been created at a branch.
 *
 * Identifiers only, matching every other creation event. Recorded at create()
 * with a zero id; the repository rewrites it in assignId() once the row exists.
 */
final class CouponCreated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $couponId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'coupon_created';
    }

    public function payload(): array
    {
        return [
            'coupon_id' => $this->couponId,
            'branch_id' => $this->branchId,
        ];
    }
}
