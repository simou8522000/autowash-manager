<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Shared\Aggregate;

use AutoWashManager\Domain\Shared\Event\EventInterface;

/**
 * Marker for an aggregate root that records domain events.
 *
 * Every aggregate in the system (Branch, Customer, Vehicle, and Booking to come)
 * records events as it changes and hands them to the repository, which releases
 * them only after a successful commit (ADR-010). This interface names that
 * shared capability so a repository or an event pipeline can depend on the
 * abstraction rather than a concrete aggregate.
 *
 * It declares ONLY the event-release surface. It deliberately says nothing about
 * identity (which is typed per aggregate), lifecycle (each aggregate has its own
 * — Branch/Customer/Vehicle are active/inactive; Booking is a state machine), or
 * any business behaviour. Keeping the shared contract this narrow is what stops
 * it becoming a god-interface (see the aggregate-infrastructure review).
 *
 * The RecordsDomainEvents trait satisfies this interface.
 */
interface AggregateRoot
{
    /**
     * Hands over the events recorded since the last release and clears the
     * buffer. Called by the repository after a successful write.
     *
     * @return list<EventInterface>
     */
    public function releaseEvents(): array;

    /**
     * Whether any events are currently buffered.
     */
    public function hasRecordedEvents(): bool;
}
