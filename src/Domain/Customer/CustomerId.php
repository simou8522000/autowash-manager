<?php

declare(strict_types=1);

namespace AutoWash\Manager\Domain\Customer;

use AutoWash\Manager\Domain\Shared\AbstractId;

/**
 * Identifier for a customer.
 *
 * Distinct from the WordPress user ID. A customer may exist without ever having
 * a WordPress account — most walk-ins never will — and conflating the two would
 * make an account a prerequisite for taking a booking.
 */
final readonly class CustomerId extends AbstractId
{
    protected static function label(): string
    {
        return 'Customer ID';
    }
}
