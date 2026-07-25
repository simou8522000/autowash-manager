<?php

declare(strict_types=1);

namespace AutoWashManager\Application\ServiceCatalog\Command;

use AutoWashManager\Domain\ServiceCatalog\ServiceId;

/**
 * The intent to return a retired service to the bookable catalogue.
 *
 * Reactivation is not merely the inverse of retirement: the name uniqueness rule
 * is re-checked, because another service may have taken the name while this one
 * was inactive.
 */
final readonly class ActivateService
{
    public function __construct(
        public ServiceId $serviceId,
    ) {
    }
}
