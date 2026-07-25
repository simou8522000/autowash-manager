<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Customer\Exception;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\PhoneNumber;
use RuntimeException;

/**
 * Raised when a customer request violates a rule that spans more than one
 * aggregate.
 *
 * WHY THIS LIVES IN APPLICATION, NOT DOMAIN. Both rules below need something the
 * Customer aggregate cannot see: the branch's state, or the other customers at
 * that branch. The aggregate never reaches across to another root, so these rules
 * — and the exception reporting them — belong to the orchestrator that does have
 * that information. Mirrors ServiceValidationException and StaffValidationException.
 *
 * Rules the aggregate CAN enforce alone (name length and emptiness, note
 * truncation, language normalisation, idempotent activation) stay in the Domain
 * and throw InvalidValueException.
 *
 * WHY duplicatePhone() EXISTS HERE WHEN THE DOMAIN ALREADY HAS ONE. The
 * repository raises CustomerPersistenceException::duplicatePhone() when the
 * database's UNIQUE(branch_id, phone) is violated. That exception is the right
 * one for an integrity breach reaching storage, but it is a persistence failure —
 * it sits beside writeFailed(), whose message deliberately carries the raw
 * database error for support. Presentation must never render that class, so a
 * duplicate an operator can actually fix is reported through this validation
 * exception instead, thrown before any write is attempted. The database
 * constraint remains the backstop against a race between the check and the
 * insert; it is simply no longer the thing an operator reads.
 */
final class CustomerValidationException extends RuntimeException
{
    public static function branchInactive(BranchId $branchId): self
    {
        return new self(
            sprintf('Branch %d is not active and cannot take on new customers.', $branchId->toInt())
        );
    }

    public static function duplicatePhone(BranchId $branchId, PhoneNumber $phone): self
    {
        return new self(
            sprintf(
                'A customer with the phone number %s already exists at branch %d. The phone number '
                . 'identifies a customer at their branch, so it cannot be shared.',
                $phone->e164,
                $branchId->toInt()
            )
        );
    }
}
