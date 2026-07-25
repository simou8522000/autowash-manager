<?php

declare(strict_types=1);

namespace AutoWashManager\Application\ServiceCatalog\Command;

use AutoWashManager\Domain\ServiceCatalog\ServiceId;

/**
 * The intent to show or hide a service on customer-facing surfaces.
 *
 * Independent of status: hiding a service does not retire it. An internal
 * service stays bookable by staff while never appearing on a public form.
 */
final readonly class ChangeServiceVisibility
{
    public function __construct(
        public ServiceId $serviceId,
        public bool $isPublic,
    ) {
    }
}
