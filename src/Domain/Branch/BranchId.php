<?php

declare(strict_types=1);

namespace AutoWash\Manager\Domain\Branch;

use AutoWash\Manager\Domain\Shared\AbstractId;

/**
 * Identifier for a branch (a physical car wash location).
 *
 * Present throughout the domain from day one per ADR-008, including on
 * installations that will only ever have a single location.
 */
final readonly class BranchId extends AbstractId
{
    protected static function label(): string
    {
        return 'Branch ID';
    }
}
