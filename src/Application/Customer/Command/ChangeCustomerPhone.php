<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Customer\Command;

use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\PhoneNumber;

/**
 * The intent to change a customer's phone number — their business identity.
 *
 * ITS OWN COMMAND, because it is the one edit that can be refused for a reason
 * outside the customer: the number must remain unique within the branch. People
 * change SIMs, so the operation is permitted; it simply cannot silently take a
 * number another customer already holds.
 *
 * The technical identity is untouched. CustomerId never changes, so a customer
 * who switches numbers keeps every vehicle and booking that points at them —
 * which is the whole reason the model carries two identities.
 */
final readonly class ChangeCustomerPhone
{
    public function __construct(
        public CustomerId $customerId,
        public PhoneNumber $phone,
    ) {
    }
}
