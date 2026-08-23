<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Loyalty\Exception;

use AutoWashManager\Domain\Loyalty\LoyaltyAccountId;
use RuntimeException;

/**
 * Raised when a loyalty account that must exist does not.
 *
 * Thrown by get(), never by find() — the pair states the caller's intent.
 */
final class LoyaltyAccountNotFoundException extends RuntimeException
{
    public static function withId(LoyaltyAccountId $id): self
    {
        return new self(sprintf('No loyalty account exists with ID %d.', $id->toInt()));
    }
}
