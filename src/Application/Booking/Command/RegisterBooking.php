<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Booking\Command;

use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Vehicle\VehicleId;
use DateTimeImmutable;

/**
 * The intent to book a wash for a customer's vehicle.
 *
 * Note what is NOT here. The branch is absent because it is derived from the
 * customer, never supplied by the caller — the same rule VehicleService applies
 * when registering a vehicle. The reference is absent because it is produced by
 * BookingReferenceGeneratorInterface inside the service. Letting a caller choose
 * either would be an opportunity to create an inconsistent booking.
 *
 * Carries Domain value objects, not raw strings: the boundary that turns
 * untrusted input into validated values sits above this, so by the time a command
 * exists every value in it is already well-formed. The lines in particular are
 * fully-built BookingLine snapshots — until the Catalogue module exists, the
 * caller is the source of the service name, price and duration.
 */
final readonly class RegisterBooking
{
    /**
     * @param list<BookingLine> $lines
     */
    public function __construct(
        public CustomerId $customerId,
        public VehicleId $vehicleId,
        public DateTimeImmutable $start,
        public array $lines,
        public ?string $notes = null,
    ) {
    }
}
