<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Customer\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A customer's details have changed.
 *
 * Carries the names of the changed fields, never their values. Old and new
 * personal data has no place in a public action payload or the event log
 * (§14.8), and the changed-field list is enough for a listener to decide
 * whether it needs to act — a marketing-sync listener cares that
 * 'marketing_consent' changed, and can then read the current value from the
 * customer if it needs it.
 */
final class CustomerUpdated extends AbstractDomainEvent
{
    /**
     * @param list<string> $changedFields
     */
    public function __construct(
        public readonly int $customerId,
        public readonly int $branchId,
        public readonly array $changedFields,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'customer_updated';
    }

    public function payload(): array
    {
        return [
            'customer_id'    => $this->customerId,
            'branch_id'      => $this->branchId,
            'changed_fields' => $this->changedFields,
        ];
    }

    public function changed(string $field): bool
    {
        return in_array($field, $this->changedFields, true);
    }
}
