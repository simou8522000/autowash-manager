<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Customer\Exception;

use AutoWashManager\Domain\Customer\CustomerId;
use RuntimeException;

/**
 * Raised when a customer that must exist does not.
 *
 * Thrown by get(), never by find(). The pair states the caller's intent: find()
 * for "look and see", get() for "this must be there".
 */
final class CustomerNotFoundException extends RuntimeException
{
    public static function withId(CustomerId $id): self
    {
        return new self(sprintf('No customer exists with ID %d.', $id->toInt()));
    }
}
