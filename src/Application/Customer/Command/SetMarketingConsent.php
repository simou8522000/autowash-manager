<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Customer\Command;

use AutoWashManager\Domain\Customer\CustomerId;

/**
 * The intent to record a customer's marketing-consent decision.
 *
 * ITS OWN COMMAND, because consent is a legal fact rather than a preference. The
 * aggregate emits an update event on every change so a later listener can record
 * when and how consent moved; folding it into a details edit would leave "when
 * did they agree, and to what?" unanswerable at exactly the moment it matters.
 *
 * Granting and withdrawing are the same operation with a different value, so
 * there is one command rather than a pair — and each is a no-op when the
 * decision has not actually changed.
 */
final readonly class SetMarketingConsent
{
    public function __construct(
        public CustomerId $customerId,
        public bool $granted,
    ) {
    }
}
