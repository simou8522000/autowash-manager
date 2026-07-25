<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Customer\Command;

use AutoWashManager\Domain\Customer\CustomerId;

/**
 * The intent to return a customer to the branch's active list.
 *
 * Unlike ActivateService, no uniqueness rule is re-checked on the way back in. A
 * customer keeps their phone number while inactive and the database holds it
 * against them, so nothing can have taken it meanwhile — the number was never
 * released. This is the same reasoning that makes ActivateStaff unconditional,
 * arrived at from the opposite direction: Staff has no uniqueness rule at all,
 * Customer has one that is never relaxed.
 */
final readonly class ActivateCustomer
{
    public function __construct(
        public CustomerId $customerId,
    ) {
    }
}
