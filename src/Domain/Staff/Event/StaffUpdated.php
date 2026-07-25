<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Staff\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A staff member's details have changed.
 *
 * Carries the changed field names, never their values — the name and phone are
 * personal data and must not travel on a public action. Consecutive changes
 * within one unit of work coalesce into a single event, exactly as
 * VehicleUpdated and ServiceUpdated do.
 */
final class StaffUpdated extends AbstractDomainEvent
{
    /**
     * @param list<string> $changedFields
     */
    public function __construct(
        public readonly int $staffId,
        public readonly int $branchId,
        public readonly array $changedFields,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'staff_updated';
    }

    public function payload(): array
    {
        return [
            'staff_id'       => $this->staffId,
            'branch_id'      => $this->branchId,
            'changed_fields' => $this->changedFields,
        ];
    }

    public function changed(string $field): bool
    {
        return in_array($field, $this->changedFields, true);
    }
}
