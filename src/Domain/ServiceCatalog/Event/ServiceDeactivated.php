<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\ServiceCatalog\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A service has been taken off the bookable catalogue.
 *
 * This is how a service is retired — there is no delete (ADR-018). Existing
 * bookings that reference it are untouched, because their lines hold snapshots
 * of the name, price and duration taken when the booking was made.
 *
 * A listener may reasonably react by warning about upcoming bookings that still
 * use this service. Recorded only on a real transition.
 */
final class ServiceDeactivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $serviceId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'service_deactivated';
    }

    public function payload(): array
    {
        return [
            'service_id' => $this->serviceId,
            'branch_id'  => $this->branchId,
        ];
    }
}
