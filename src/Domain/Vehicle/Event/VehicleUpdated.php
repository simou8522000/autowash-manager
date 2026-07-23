<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A vehicle's details have changed.
 *
 * Carries the changed field names, never their values — the plate especially is
 * kept out of the payload (§14.8). Ownership changes do NOT flow through this
 * event; they have their own VehicleOwnershipTransferred, because a change of
 * owner is a distinct business fact that downstream features react to
 * differently from a colour correction.
 */
final class VehicleUpdated extends AbstractDomainEvent
{
    /**
     * @param list<string> $changedFields
     */
    public function __construct(
        public readonly int $vehicleId,
        public readonly int $branchId,
        public readonly array $changedFields,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'vehicle_updated';
    }

    public function payload(): array
    {
        return [
            'vehicle_id'     => $this->vehicleId,
            'branch_id'      => $this->branchId,
            'changed_fields' => $this->changedFields,
        ];
    }

    public function changed(string $field): bool
    {
        return in_array($field, $this->changedFields, true);
    }
}
