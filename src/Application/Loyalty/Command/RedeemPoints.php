<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Loyalty\Command;

use AutoWashManager\Domain\Loyalty\LoyaltyAccountId;

/**
 * The intent to redeem points from a loyalty account.
 */
final readonly class RedeemPoints
{
    public function __construct(
        public LoyaltyAccountId $accountId,
        public int $points,
    ) {
    }
}
