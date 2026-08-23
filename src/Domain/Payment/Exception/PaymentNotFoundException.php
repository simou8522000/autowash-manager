<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Payment\Exception;

use AutoWashManager\Domain\Payment\PaymentId;
use RuntimeException;

/**
 * Raised when a payment that must exist does not.
 *
 * Thrown by get(), never by find() — the pair states the caller's intent, as
 * everywhere else in the project.
 */
final class PaymentNotFoundException extends RuntimeException
{
    public static function withId(PaymentId $id): self
    {
        return new self(sprintf('No payment exists with ID %d.', $id->toInt()));
    }
}
