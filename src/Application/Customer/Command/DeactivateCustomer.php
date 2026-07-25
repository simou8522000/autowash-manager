<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Customer\Command;

use AutoWashManager\Domain\Customer\CustomerId;

/**
 * The intent to take a customer off the branch's active list.
 *
 * THIS IS NOT ERASURE, and the distinction is legal rather than stylistic. This
 * is the everyday "remove them from my list": the customer, their vehicles and
 * their booking history all survive, and they can be reinstated. Deleting the
 * personal data of someone who exercises a right to erasure is a separate,
 * deliberate anonymisation flow that preserves financial records — a future
 * module, and one that must never be reached through this command (ADR-018).
 *
 * The command says nothing about why. Reasons are a customer-relationship
 * concern, not a status flag.
 */
final readonly class DeactivateCustomer
{
    public function __construct(
        public CustomerId $customerId,
    ) {
    }
}
