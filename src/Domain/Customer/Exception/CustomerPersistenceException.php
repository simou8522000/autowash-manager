<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Customer\Exception;

use AutoWashManager\Domain\Shared\PhoneNumber;
use RuntimeException;

/**
 * Raised when a customer cannot be written.
 *
 * Distinguishes a duplicate phone from a generic failure: the first is a user
 * error with an obvious fix ("this number is already on file"), the second is
 * an operational problem for support.
 */
final class CustomerPersistenceException extends RuntimeException
{
    public static function duplicatePhone(PhoneNumber $phone): self
    {
        return new self(
            sprintf(
                'A customer with the phone number %s already exists at this branch. '
                . 'The phone number is the customer identity and must be unique per branch.',
                $phone->e164
            )
        );
    }

    public static function writeFailed(string $operation, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Customer %s failed.%s',
                $operation,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }
}
