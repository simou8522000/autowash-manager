<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Customer\Command;

use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\Name\CustomerName;
use AutoWashManager\Domain\Shared\EmailAddress;

/**
 * The intent to correct a customer's descriptive details.
 *
 * THE PHONE IS DELIBERATELY ABSENT. It is the customer's business identity and
 * changing it must re-check per-branch uniqueness, so it travels as its own
 * command rather than riding along with a name correction. Merging the two would
 * make every name edit pay for a uniqueness query it does not need.
 *
 * MARKETING CONSENT IS ALSO ABSENT, for a different reason: consent is a legal
 * fact with its own audit trail, and burying it in a details form would make
 * "when did they agree?" unanswerable.
 *
 * A NAME CHANGE MAY CHANGE THE TYPE. An individual who registers a company
 * becomes a business customer by being given a BusinessName — which is exactly
 * why the name is one polymorphic value rather than a fixed set of fields.
 *
 * A null email or note means "not held", and clearing an existing one is a real
 * change the aggregate records.
 */
final readonly class UpdateCustomerDetails
{
    public function __construct(
        public CustomerId $customerId,
        public CustomerName $name,
        public ?EmailAddress $email = null,
        public ?string $notes = null,
        public ?string $preferredLanguage = null,
    ) {
    }
}
