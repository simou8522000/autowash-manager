<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Loyalty;

use AutoWashManager\Domain\Shared\AbstractId;

/**
 * Identifier for a loyalty account.
 *
 * Surrogate identity. An account belongs to one customer at a branch, but the
 * customer id is a reference into another aggregate, not this account's key — the
 * account has its own lifecycle (a points balance that moves) and its own id.
 */
final readonly class LoyaltyAccountId extends AbstractId
{
    protected static function label(): string
    {
        return 'Loyalty Account ID';
    }
}
