<?php

declare(strict_types=1);

namespace AutoWashManager\Application\ServiceCatalog;

use AutoWashManager\Domain\ServiceCatalog\ServiceId;

/**
 * One line of a booking request: a catalogue service and how many of it.
 *
 * Deliberately carries no price, name or duration. Those are read from the
 * catalogue at assembly time and snapshotted — letting a caller supply them
 * would make it possible to book a service at a price the branch never set,
 * which is precisely what the assembler exists to prevent.
 */
final readonly class RequestedService
{
    public function __construct(
        public ServiceId $serviceId,
        public int $quantity = 1,
    ) {
    }
}
