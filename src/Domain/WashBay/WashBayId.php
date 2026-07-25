<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\WashBay;

use AutoWashManager\Domain\Shared\AbstractId;

/**
 * Identifier for a wash bay.
 *
 * Surrogate identity. The label painted on the floor is not identity: bays get
 * renumbered when a branch is rebuilt, and a retired bay's label is free to be
 * reused. The numeric key is what the scheduling and assignment modules will
 * reference, and it survives every relabelling.
 */
final readonly class WashBayId extends AbstractId
{
    protected static function label(): string
    {
        return 'Wash Bay ID';
    }
}
