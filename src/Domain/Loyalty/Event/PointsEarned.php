<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Loyalty\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * Points have been credited to a loyalty account.
 *
 * Carries both the delta and the resulting balance: a listener (a tier
 * promotion, a "you can now redeem" nudge) acts on one or the other, and both
 * are facts fixed at the moment they are recorded.
 */
final class PointsEarned extends AbstractDomainEvent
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
        return 'loyalty_points_earned';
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
