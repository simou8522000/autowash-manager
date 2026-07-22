<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Event;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Base for domain events.
 *
 * Supplies the occurrence timestamp so individual events only declare their own
 * payload. Subclasses should be `final` and use readonly promoted properties, so
 * that an event cannot be mutated after dispatch — a listener must never be able
 * to alter what a later listener sees.
 *
 * Example:
 *
 *     final class BookingCreated extends AbstractDomainEvent
 *     {
 *         public function __construct(
 *             public readonly int $bookingId,
 *             public readonly int $branchId,
 *         ) {
 *             parent::__construct();
 *         }
 *
 *         public function name(): string
 *         {
 *             return 'booking_created';
 *         }
 *
 *         public function payload(): array
 *         {
 *             return ['booking_id' => $this->bookingId, 'branch_id' => $this->branchId];
 *         }
 *     }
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
