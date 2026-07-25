<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Customer\Command;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\Name\CustomerName;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\PhoneNumber;

/**
 * The intent to register a customer at a branch.
 *
 * The branch is supplied rather than derived: a customer belongs to a branch
 * directly, with no parent aggregate to infer it from — the same shape as
 * CreateService and CreateStaff.
 *
 * THE NAME ARRIVES AS A CustomerName, NOT AS FIELDS. Whether this is a person or
 * an organisation is decided by which implementation is passed, and the type is
 * read back off it. Carrying `type` as a separate field would allow a caller to
 * describe an Individual holding a company name — a contradiction the Domain
 * exists to prevent.
 *
 * Carries Domain value objects, not raw strings. The phone is already a validated
 * PhoneNumber by the time a command exists; the boundary that turns untrusted
 * input into values sits above this.
 */
final readonly class CreateCustomer
{
    public function __construct(
        public BranchId $branchId,
        public CustomerName $name,
        public PhoneNumber $phone,
        public ?EmailAddress $email = null,
        public ?string $notes = null,
        public bool $marketingConsent = false,
        public ?string $preferredLanguage = null,
    ) {
    }
}
