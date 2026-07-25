<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\ServiceCatalog\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A service's details have changed.
 *
 * Carries the changed field names, never their values. Consecutive changes
 * within one unit of work coalesce into a single event, exactly as
 * VehicleUpdated does.
 *
 * A PRICE CHANGE DOES NOT FLOW THROUGH HERE. It has its own
 * ServicePriceChanged, because money moving is a distinct business fact that
 * downstream features — audit, reporting, operator notification — react to
 * differently from a description correction.
 */
final class ServiceUpdated extends AbstractDomainEvent
{
    /**
     * @param list<string> $changedFields
     */
    public function __construct(
        public readonly int $serviceId,
        public readonly int $branchId,
        public readonly array $changedFields,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'service_updated';
    }

    public function payload(): array
    {
        return [
            'service_id'     => $this->serviceId,
            'branch_id'      => $this->branchId,
            'changed_fields' => $this->changedFields,
        ];
    }

    public function changed(string $field): bool
    {
        return in_array($field, $this->changedFields, true);
    }
}
