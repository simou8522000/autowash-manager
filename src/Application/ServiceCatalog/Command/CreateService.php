<?php

declare(strict_types=1);

namespace AutoWashManager\Application\ServiceCatalog\Command;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Money;

/**
 * The intent to add a service to a branch's catalogue.
 *
 * The branch is supplied rather than derived: unlike a vehicle, which takes its
 * branch from its owning customer, a service belongs to a branch directly and
 * there is no parent aggregate to infer it from.
 *
 * Carries Domain value objects, not raw strings — the boundary that turns
 * untrusted input into validated values sits above this.
 */
final readonly class CreateService
{
    public function __construct(
        public BranchId $branchId,
        public string $name,
        public Money $price,
        public int $durationMinutes,
        public ?string $description = null,
        public bool $isPublic = true,
        public int $displayOrder = 0,
    ) {
    }
}
