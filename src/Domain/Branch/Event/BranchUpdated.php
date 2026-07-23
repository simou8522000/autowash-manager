<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A branch's details have changed.
 *
 * Carries the list of changed field names rather than before/after values.
 * Including old values would put a branch's full contact details into the event
 * log and into every third-party listener on the mirrored WordPress action,
 * which is more personal data than a change notification needs (§14.8). A
 * listener that genuinely needs the old value should keep its own record.
 *
 * Schedule and currency changes are reported through this event too; they are
 * distinguishable by the changed-field list.
 */
final class BranchUpdated extends AbstractDomainEvent
{
    /**
     * @param list<string> $changedFields
     */
    public function __construct(
        public readonly int $branchId,
        public readonly string $slug,
        public readonly array $changedFields,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'branch_updated';
    }

    public function payload(): array
    {
        return [
            'branch_id'      => $this->branchId,
            'slug'           => $this->slug,
            'changed_fields' => $this->changedFields,
        ];
    }

    public function changed(string $field): bool
    {
        return in_array($field, $this->changedFields, true);
    }
}
