<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A vehicle has changed owner.
 *
 * This is a distinct event, not a generic update, because a change of ownership
 * is a business fact with its own downstream consequences: loyalty attribution
 * moves, the previous owner's vehicle list shrinks, the new owner's grows, and a
 * notification may be warranted. Folding it into VehicleUpdated would hide all
 * of that behind a "changed_fields" entry.
 *
 * Both customer ids are carried so a listener can adjust both sides without a
 * second query. The transfer is always within one branch (enforced by the
 * aggregate), so no branch changes.
 */
final class VehicleOwnershipTransferred extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $vehicleId,
        public readonly int $branchId,
        public readonly int $previousCustomerId,
        public readonly int $newCustomerId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'vehicle_ownership_transferred';
    }

    public function payload(): array
    {
        return [
            'vehicle_id'           => $this->vehicleId,
            'branch_id'            => $this->branchId,
            'previous_customer_id' => $this->previousCustomerId,
            'new_customer_id'      => $this->newCustomerId,
        ];
    }
}
