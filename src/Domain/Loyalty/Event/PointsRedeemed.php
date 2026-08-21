<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Loyalty\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * Points have been redeemed from a loyalty account.
 *
 * Carries the delta redeemed and the resulting balance.
 */
final class PointsRedeemed extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $loyaltyAccountId,
        public readonly int $branchId,
        public readonly int $points,
        public readonly int $balance,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'loyalty_points_redeemed';
    }

    public function payload(): array
    {
        return [
            'loyalty_account_id' => $this->loyaltyAccountId,
            'branch_id'          => $this->branchId,
            'points'             => $this->points,
            'balance'            => $this->balance,
        ];
    }
}
