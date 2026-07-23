<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Customer\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A customer has been returned to the active roster.
 *
 * Emitted only on an actual transition, so a listener can treat every
 * occurrence as a real state change without de-duplicating.
 */
final class CustomerActivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $customerId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'customer_activated';
    }

    public function payload(): array
    {
        return [
            'customer_id' => $this->customerId,
            'branch_id'   => $this->branchId,
        ];
    }
}
