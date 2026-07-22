<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Event;

use DateTimeImmutable;

/**
 * Contract for a domain event.
 *
 * Domain events record that something business-meaningful has already happened.
 * They are immutable and named in the past tense — BookingConfirmed, never
 * ConfirmBooking. An event is a statement of fact, not an instruction.
 *
 * Events exist so that BookingService::create() does not accumulate a new
 * responsibility on every release. Without them, each feature adds a line to a
 * method that should be stable: send confirmation, award loyalty points, notify
 * staff, sync calendar, fire webhook, write audit entry. With them, the service
 * emits BookingCreated and finishes; every downstream concern is a listener
 * added without touching the service (ADR-010).
 */
interface EventInterface
{
    /**
     * Stable machine name, used for the mirrored WordPress action.
     *
     * Convention: snake_case without the plugin prefix — the dispatcher adds it.
     * For example 'booking_created' becomes the action 'autowash_booking_created'.
     */
    public function name(): string;

    /**
     * When the event occurred. Always UTC (ARCHITECTURE.md §10.5).
     */
    public function occurredAt(): DateTimeImmutable;

    /**
     * Scalar representation of the event payload.
     *
     * Used for the mirrored WordPress action and for the audit trail. Must
     * contain no objects, so that third-party listeners and the event log are
     * never coupled to our internal object graph.
     *
     * @return array<string, scalar|array<array-key, scalar|null>|null>
     */
    public function payload(): array;
}
