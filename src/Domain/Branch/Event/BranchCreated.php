<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A new branch has been persisted.
 *
 * Dispatched after commit (ADR-010), so a listener can safely assume the branch
 * exists and is readable.
 *
 * Anticipated listeners: audit trail, and — once branches become a visible
 * feature — a notice prompting the operator to configure opening hours, since a
 * new branch is created closed.
 */
final class BranchCreated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $branchId,
        public readonly string $slug,
        public readonly string $name,
        public readonly string $currency,
        public readonly string $timezone,
        public readonly bool $isDefault,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'branch_created';
    }

    public function payload(): array
    {
        return [
            'branch_id'  => $this->branchId,
            'slug'       => $this->slug,
            'name'       => $this->name,
            'currency'   => $this->currency,
            'timezone'   => $this->timezone,
            'is_default' => $this->isDefault,
        ];
    }
}
