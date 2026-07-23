<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A branch has begun trading.
 *
 * Emitted only on an actual transition. Activating an already-active branch is
 * idempotent and silent, so a listener can treat every occurrence as a real
 * state change rather than having to de-duplicate.
 */
final class BranchActivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $branchId,
        public readonly string $slug,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'branch_activated';
    }

    public function payload(): array
    {
        return [
            'branch_id' => $this->branchId,
            'slug'      => $this->slug,
        ];
    }
}
