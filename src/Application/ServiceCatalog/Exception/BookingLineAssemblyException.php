<?php

declare(strict_types=1);

namespace AutoWashManager\Application\ServiceCatalog\Exception;

use AutoWashManager\Domain\Branch\BranchId;
use RuntimeException;

/**
 * Raised when a booking request cannot be turned into line snapshots.
 *
 * Every case below is a cross-aggregate fact: whether a service exists at this
 * branch, and whether it is still bookable. Neither the Booking aggregate nor
 * the Service aggregate can answer those alone, which is exactly why the
 * assembler — and this exception — live in the Application layer.
 *
 * Field-level failures (a quantity below one, a negative price) are NOT reported
 * here: they belong to BookingLine and throw InvalidValueException from the
 * Domain, unchanged.
 */
final class BookingLineAssemblyException extends RuntimeException
{
    /**
     * @param list<int> $ids
     */
    public static function unknownServices(BranchId $branchId, array $ids): self
    {
        return new self(
            sprintf(
                'Service(s) %s are not in branch %d\'s catalogue and cannot be booked.',
                implode(', ', $ids),
                $branchId->toInt()
            )
        );
    }

    public static function serviceNotBookable(int $serviceId, string $name): self
    {
        return new self(
            sprintf(
                'Service %d ("%s") is retired and cannot be added to a new booking. '
                . 'Existing bookings that already include it are unaffected.',
                $serviceId,
                $name
            )
        );
    }

    /**
     * @param list<int> $ids
     */
    public static function duplicateServices(array $ids): self
    {
        return new self(
            sprintf(
                'Service(s) %s were requested more than once. Use the quantity on a single '
                . 'line instead of repeating the service.',
                implode(', ', $ids)
            )
        );
    }
}
