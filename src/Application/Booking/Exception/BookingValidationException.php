<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Booking\Exception;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Vehicle\VehicleId;
use DateTimeImmutable;
use RuntimeException;

/**
 * Raised when a booking request violates a rule that spans more than one
 * aggregate, or that depends on the clock.
 *
 * WHY THIS LIVES IN APPLICATION, NOT DOMAIN. Every rule below needs something the
 * Booking aggregate cannot see: another aggregate's state (is the branch active?
 * does this vehicle belong to this customer?) or the current time (is this start
 * in the past?). The Domain is deliberately clock-free and never reaches across
 * to another root, so these rules — and the exception that reports them — belong
 * to the orchestration layer that does have that information.
 *
 * Rules the aggregate CAN enforce alone (at least one line, uniform currency,
 * legal status transitions) stay in the Domain and throw Domain exceptions.
 */
final class BookingValidationException extends RuntimeException
{
    public static function startInThePast(DateTimeImmutable $start, DateTimeImmutable $now): self
    {
        return new self(
            sprintf(
                'A booking cannot start in the past: %s is earlier than %s.',
                $start->format(DATE_ATOM),
                $now->format(DATE_ATOM)
            )
        );
    }

    public static function branchInactive(BranchId $branchId): self
    {
        return new self(
            sprintf('Branch %d is not active and cannot take bookings.', $branchId->toInt())
        );
    }

    public static function customerInactive(CustomerId $customerId): self
    {
        return new self(
            sprintf('Customer %d is not active and cannot make a booking.', $customerId->toInt())
        );
    }

    public static function vehicleInactive(VehicleId $vehicleId): self
    {
        return new self(
            sprintf('Vehicle %d is not active and cannot be booked in.', $vehicleId->toInt())
        );
    }

    public static function vehicleNotOwnedBy(VehicleId $vehicleId, CustomerId $customerId): self
    {
        return new self(
            sprintf(
                'Vehicle %d does not belong to customer %d. A booking must be for the '
                . "customer's own vehicle.",
                $vehicleId->toInt(),
                $customerId->toInt()
            )
        );
    }

    public static function vehicleAtDifferentBranch(
        VehicleId $vehicleId,
        BranchId $vehicleBranch,
        BranchId $bookingBranch,
    ): self {
        return new self(
            sprintf(
                'Vehicle %d belongs to branch %d but the booking is at branch %d.',
                $vehicleId->toInt(),
                $vehicleBranch->toInt(),
                $bookingBranch->toInt()
            )
        );
    }

    public static function lineCurrencyMismatch(string $branchCurrency, string $lineCurrency): self
    {
        return new self(
            sprintf(
                'Booking lines must be priced in the branch currency %s, but %s was given.',
                $branchCurrency,
                $lineCurrency
            )
        );
    }
}
