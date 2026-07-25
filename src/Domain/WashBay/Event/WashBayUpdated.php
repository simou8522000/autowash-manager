<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\WashBay\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A wash bay's details have changed.
 *
 * Carries the changed field names, never their values — a listener that needs the
 * new label reads the record, so the event can never go stale. Consecutive
 * changes within one unit of work coalesce into a single event, exactly as
 * ServiceUpdated and StaffUpdated do.
 */
final class WashBayUpdated extends AbstractDomainEvent
{
    /**
     * @param list<string> $changedFields
     */
    public function __construct(
        public readonly int $washBayId,
        public readonly int $branchId,
        public readonly array $changedFields,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'wash_bay_updated';
    }

    public function payload(): array
    {
        return [
            'wash_bay_id'    => $this->washBayId,
            'branch_id'      => $this->branchId,
            'changed_fields' => $this->changedFields,
        ];
    }

    public function changed(string $field): bool
    {
        return in_array($field, $this->changedFields, true);
    }
}
