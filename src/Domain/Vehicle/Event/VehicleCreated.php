<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A new vehicle has been registered.
 *
 * The payload carries identifiers and the type only. The plate is deliberately
 * excluded: a registration plate is personal data once linked to an owner, and
 * this payload is mirrored to a public WordPress action and the event log
 * (§14.8). A listener needing the plate loads the vehicle by id.
 */
final class VehicleCreated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $vehicleId,
        public readonly int $branchId,
        public readonly int $customerId,
        public readonly string $type,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'vehicle_created';
    }

    public function payload(): array
    {
        return [
            'vehicle_id'  => $this->vehicleId,
            'branch_id'   => $this->branchId,
            'customer_id' => $this->customerId,
            'type'        => $this->type,
        ];
    }
}
