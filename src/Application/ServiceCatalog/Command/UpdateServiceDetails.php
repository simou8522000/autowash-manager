<?php

declare(strict_types=1);

namespace AutoWashManager\Application\ServiceCatalog\Command;

use AutoWashManager\Domain\ServiceCatalog\ServiceId;

/**
 * The intent to correct a service's descriptive details.
 *
 * Price is deliberately absent — repricing is its own command, because it is a
 * financial act with its own domain event, not a detail edit.
 */
final readonly class UpdateServiceDetails
{
    public function __construct(
        public ServiceId $serviceId,
        public string $name,
        public int $durationMinutes,
        public ?string $description = null,
    ) {
    }
}
