<?php

declare(strict_types=1);

namespace AutoWashManager\Application\ServiceCatalog\Exception;

use AutoWashManager\Domain\Branch\BranchId;
use RuntimeException;

/**
 * Raised when a catalogue request violates a rule that spans more than one
 * aggregate.
 *
 * WHY THIS LIVES IN APPLICATION, NOT DOMAIN. Every rule below needs something the
 * Service aggregate cannot see: the branch's state and currency, or the other
 * services at that branch. The aggregate never reaches across to another root,
 * so these rules — and the exception reporting them — belong to the orchestrator
 * that does have that information.
 *
 * Rules the aggregate CAN enforce alone (name not empty, duration at least a
 * minute, price not negative, price currency unchanged) stay in the Domain and
 * throw InvalidValueException.
 *
 * Mirrors BookingValidationException exactly.
 */
final class ServiceValidationException extends RuntimeException
{
    public static function branchInactive(BranchId $branchId): self
    {
        return new self(
            sprintf('Branch %d is not active and cannot have catalogue services.', $branchId->toInt())
        );
    }

    public static function priceCurrencyMismatch(string $branchCurrency, string $priceCurrency): self
    {
        return new self(
            sprintf(
                'A service must be priced in the branch currency %s, but %s was given.',
                $branchCurrency,
                $priceCurrency
            )
        );
    }

    public static function duplicateActiveName(BranchId $branchId, string $name): self
    {
        return new self(
            sprintf(
                'An active service named "%s" already exists at branch %d. Retire it first, or choose '
                . 'another name.',
                $name,
                $branchId->toInt()
            )
        );
    }

    /**
     * @param list<int> $ids
     */
    public static function servicesNotAtBranch(BranchId $branchId, array $ids): self
    {
        return new self(
            sprintf(
                'Service(s) %s do not belong to branch %d and cannot be reordered by it.',
                implode(', ', $ids),
                $branchId->toInt()
            )
        );
    }

    /**
     * @param list<int> $ids
     */
    public static function duplicateServiceIds(array $ids): self
    {
        return new self(
            sprintf(
                'A reorder must list each service once; %s appeared more than once.',
                implode(', ', $ids)
            )
        );
    }
}
