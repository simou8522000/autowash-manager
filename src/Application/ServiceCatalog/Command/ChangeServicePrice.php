<?php

declare(strict_types=1);

namespace AutoWashManager\Application\ServiceCatalog\Command;

use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\Shared\Money;

/**
 * The intent to reprice a service.
 *
 * Affects future bookings only: existing booking lines hold snapshots taken when
 * the booking was made, so nothing already sold is repriced.
 */
final readonly class ChangeServicePrice
{
    public function __construct(
        public ServiceId $serviceId,
        public Money $price,
    ) {
    }
}
