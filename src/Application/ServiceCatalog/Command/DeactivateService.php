<?php

declare(strict_types=1);

namespace AutoWashManager\Application\ServiceCatalog\Command;

use AutoWashManager\Domain\ServiceCatalog\ServiceId;

/**
 * The intent to retire a service.
 *
 * This is the only removal there is (ADR-018). Bookings that already reference
 * the service are untouched — their lines hold snapshots.
 */
final readonly class DeactivateService
{
    public function __construct(
        public ServiceId $serviceId,
    ) {
    }
}
