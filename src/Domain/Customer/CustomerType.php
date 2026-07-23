<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Customer;

/**
 * Whether a customer is a person or an organisation.
 *
 * This is not cosmetic. The type determines the shape of the customer's name
 * (a person has a first and last name; a business has a company name), and it
 * is the seam that later divergence — VAT handling, invoicing, legal-entity
 * fields — hangs from. Storing it explicitly means "all business customers" is
 * an indexed query rather than a guess based on which name fields are populated.
 *
 * The type is always consistent with the name value object: a customer's
 * CustomerName reports its own type, and the entity derives from it, so an
 * Individual can never hold a company name.
 *
 * @see Name\CustomerName
 */
enum CustomerType: string
{
    case Individual = 'individual';
    case Business   = 'business';

    public function isBusiness(): bool
    {
        return self::Business === $this;
    }

    public function isIndividual(): bool
    {
        return self::Individual === $this;
    }
}
