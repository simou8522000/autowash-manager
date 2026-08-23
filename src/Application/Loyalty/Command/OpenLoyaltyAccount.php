<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Loyalty\Command;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;

/**
 * The intent to open a loyalty account for a customer at a branch.
 */
final readonly class OpenLoyaltyAccount
{
    public function __construct(
        public BranchId $branchId,
        public CustomerId $customerId,
    ) {
    }
}
