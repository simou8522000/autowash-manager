<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\ServiceCatalog\Exception;

use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use RuntimeException;

/**
 * Raised when a service that must exist does not.
 *
 * Thrown by get(), never by find() — the pair states the caller's intent, exactly
 * as with VehicleNotFoundException and BookingNotFoundException.
 */
final class ServiceNotFoundException extends RuntimeException
{
    public static function withId(ServiceId $id): self
    {
        return new self(sprintf('No service exists with ID %d.', $id->toInt()));
    }
}
