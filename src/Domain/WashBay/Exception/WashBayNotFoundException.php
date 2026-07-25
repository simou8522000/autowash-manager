<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\WashBay\Exception;

use AutoWashManager\Domain\WashBay\WashBayId;
use RuntimeException;

/**
 * Raised when a wash bay that must exist does not.
 *
 * Thrown by get(), never by find() — the pair states the caller's intent, exactly
 * as with ServiceNotFoundException and StaffNotFoundException.
 */
final class WashBayNotFoundException extends RuntimeException
{
    public static function withId(WashBayId $id): self
    {
        return new self(sprintf('No wash bay exists with ID %d.', $id->toInt()));
    }
}
