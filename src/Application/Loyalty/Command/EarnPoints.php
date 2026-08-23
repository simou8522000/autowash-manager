<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Loyalty\Command;

use AutoWashManager\Domain\Loyalty\LoyaltyAccountId;

/**
 * The intent to credit points to a loyalty account.
 */
final readonly class EarnPoints
{
    public function __construct(
        public LoyaltyAccountId $accountId,
        public int $points,
    ) {
    }
}
