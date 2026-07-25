<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Staff\Exception;

use AutoWashManager\Domain\Staff\StaffId;
use RuntimeException;

/**
 * Raised when a staff member that must exist does not.
 *
 * Thrown by get(), never by find() — the pair states the caller's intent, exactly
 * as with VehicleNotFoundException and ServiceNotFoundException.
 */
final class StaffNotFoundException extends RuntimeException
{
    public static function withId(StaffId $id): self
    {
        return new self(sprintf('No staff member exists with ID %d.', $id->toInt()));
    }
}
