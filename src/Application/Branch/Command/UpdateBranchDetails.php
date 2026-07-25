<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Branch\Command;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Shared\Timezone;

/**
 * The intent to correct a branch's details.
 *
 * THE SLUG IS ABSENT DELIBERATELY. It is a permanent identifier once anything
 * references the branch, and the aggregate has no method to change it — renaming
 * explicitly does not regenerate it. Offering it on an edit form would imply an
 * operation the domain refuses.
 *
 * Currency is present but guarded: the aggregate consults
 * CurrencyChangeGuardInterface and refuses once financial records exist, because
 * stored amounts are minor units with no currency of their own and reinterpreting
 * them would silently rewrite history.
 *
 * A null phone or email means "no value held", and clearing an existing one is a
 * real change the aggregate records.
 *
 * @param list<string> $addressLines
 */
final readonly class UpdateBranchDetails
{
    /**
     * @param list<string> $addressLines
     */
    public function __construct(
        public BranchId $branchId,
        public string $name,
        public Timezone $timezone,
        public Currency $currency,
        public ?PhoneNumber $phone = null,
        public ?EmailAddress $email = null,
        public array $addressLines = [],
        public ?string $city = null,
        public ?string $countryCode = null,
    ) {
    }
}
