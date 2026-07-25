<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Branch\Command;

use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Timezone;

/**
 * The intent to open a branch.
 *
 * Carries Domain value objects, not raw strings: by the time a command exists,
 * the timezone is a real timezone and the currency a real ISO code. The boundary
 * that turns untrusted input into values sits above this, in the Presentation
 * layer — the same shape as CreateStaff and CreateService.
 *
 * The slug is optional. Left null, the service derives it from the name, which
 * is what the admin form does: an operator names a location, they do not think
 * about URL identifiers. Supplying one explicitly stays possible because a slug
 * is permanent once bookings reference the branch, and an importer may need to
 * preserve an existing one.
 *
 * NOT HERE: opening hours, contact details and address. A branch is created with
 * a name, a timezone and a currency — the three things that cannot be changed
 * casually afterwards — and everything else is edited once it exists. Asking for
 * fourteen fields before an operator can save anything is how a setup screen
 * gets abandoned.
 */
final readonly class CreateBranch
{
    public function __construct(
        public string $name,
        public Timezone $timezone,
        public Currency $currency,
        public ?Slug $slug = null,
    ) {
    }
}
