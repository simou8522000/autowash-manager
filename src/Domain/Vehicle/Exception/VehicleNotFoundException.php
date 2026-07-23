<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle\Exception;

use AutoWashManager\Domain\Vehicle\VehicleId;
use RuntimeException;

/**
 * Raised when a vehicle that must exist does not.
 *
 * Thrown by get(), never by find() — the pair states the caller's intent.
 */
final class VehicleNotFoundException extends RuntimeException
{
    public static function withId(VehicleId $id): self
    {
        return new self(sprintf('No vehicle exists with ID %d.', $id->toInt()));
    }
}
