<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\ServiceCatalog;

use AutoWashManager\Domain\Shared\AbstractId;

/**
 * Identifier for a catalogue service.
 *
 * Surrogate identity. The name is a business label, not identity: it is editable,
 * and it may legitimately be reused once an old service has been retired. Every
 * booking line already references this id, so it must stay stable through a
 * rename or a price change — which is exactly what a surrogate key buys.
 */
final readonly class ServiceId extends AbstractId
{
    protected static function label(): string
    {
        return 'Service ID';
    }
}
