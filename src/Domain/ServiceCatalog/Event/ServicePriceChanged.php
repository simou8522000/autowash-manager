<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\ServiceCatalog\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A service's price has changed.
 *
 * DISTINCT FROM ServiceUpdated, NEVER FOLDED INTO IT. A price change is a
 * financial fact: it silently alters the cost of every FUTURE booking, and an
 * operator questioning their revenue needs to know exactly when the number
 * moved and what it moved from. Hiding that behind a "changed_fields" entry
 * would make the catalogue's most consequential edit indistinguishable from a
 * typo correction.
 *
 * Both amounts travel as integer minor units with the currency beside them, so
 * the payload is self-describing — a bare integer with the currency held
 * elsewhere is how amounts get misread by a factor of 100 for zero-decimal
 * currencies. Money is not personal data.
 *
 * Existing bookings are unaffected: their lines hold snapshots taken when the
 * booking was made. This event announces a change to future pricing only.
 */
final class ServicePriceChanged extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $serviceId,
        public readonly int $branchId,
        public readonly int $previousMinorUnits,
        public readonly int $newMinorUnits,
        public readonly string $currency,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'service_price_changed';
    }

    public function payload(): array
    {
        return [
            'service_id'           => $this->serviceId,
            'branch_id'            => $this->branchId,
            'previous_minor_units' => $this->previousMinorUnits,
            'new_minor_units'      => $this->newMinorUnits,
            'currency'             => $this->currency,
        ];
    }
}
