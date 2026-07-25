<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\ServiceCatalog\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A service has been returned to the bookable catalogue.
 *
 * Recorded only on a real transition. Activating an already-active service is a
 * no-op and records nothing, so a listener can trust that this event means the
 * service genuinely became bookable at this moment.
 */
final class ServiceActivated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $serviceId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'service_activated';
    }

    public function payload(): array
    {
        return [
            'service_id' => $this->serviceId,
            'branch_id'  => $this->branchId,
        ];
    }
}
