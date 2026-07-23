<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Shared\Event;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Base for domain events.
 *
 * Supplies the occurrence timestamp so individual events only declare their own
 * payload. Subclasses should be `final` and use readonly promoted properties, so
 * that an event cannot be mutated after it is recorded — a listener must never
 * be able to alter what a later listener sees.
 *
 * Lives in Domain because a domain event is a domain concept (ADR-017). It has
 * no dependency on any framework and is constructed with WordPress unloaded, so
 * every event and every emitter remains unit-testable.
 */
abstract class AbstractDomainEvent implements EventInterface
{
    private readonly DateTimeImmutable $occurredAt;

    public function __construct(?DateTimeImmutable $occurredAt = null)
    {
        $this->occurredAt = $occurredAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    final public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
