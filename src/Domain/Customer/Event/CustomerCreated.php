<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Customer\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A new customer has been persisted.
 *
 * PII IS DELIBERATELY EXCLUDED from the payload. The name, phone and email are
 * personal data, and this payload is mirrored to a public WordPress action and
 * written to the event log (ARCHITECTURE.md §14.8). A listener that needs the
 * customer's details — a welcome-message sender, for instance — loads the
 * customer by id; it does not receive the phone number in the event. The payload
 * carries only what identifies the record and what a listener needs to decide
 * whether it cares: the id, the branch, and the type.
 *
 * Anticipated listeners: audit trail, welcome notification (future), loyalty
 * enrolment (future).
 */
final class CustomerCreated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $customerId,
        public readonly int $branchId,
        public readonly string $type,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'customer_created';
    }

    public function payload(): array
    {
        return [
            'customer_id' => $this->customerId,
            'branch_id'   => $this->branchId,
            'type'        => $this->type,
        ];
    }
}
