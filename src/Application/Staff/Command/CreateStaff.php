<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Staff\Command;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\PhoneNumber;

/**
 * The intent to add a person to a branch's roster.
 *
 * The branch is supplied rather than derived: a staff member belongs to a branch
 * directly, with no parent aggregate to infer it from — the same shape as
 * CreateService.
 *
 * Carries Domain value objects, not raw strings. The phone is already a validated
 * PhoneNumber by the time a command exists; the boundary that turns untrusted
 * input into values sits above this.
 */
final readonly class CreateStaff
{
    public function __construct(
        public BranchId $branchId,
        public string $fullName,
        public ?PhoneNumber $phone = null,
        public int $displayOrder = 0,
        public ?string $role = null,
        public int $commissionPct = 0,
    ) {
    }
}
