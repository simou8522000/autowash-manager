<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Shared\Aggregate;

use AutoWashManager\Domain\Shared\Event\AggregateIdBackfill;
use AutoWashManager\Domain\Shared\Event\EventInterface;

/**
 * The domain-event buffer shared by every aggregate root.
 *
 * This is pure infrastructure with no domain content: it holds recorded events
 * and hands them over on release. It was extracted from Branch, Customer and
 * Vehicle once the rule of three was met (aggregate-infrastructure review),
 * because the buffer, releaseEvents() and hasRecordedEvents() were byte-identical
 * across all three.
 *
 * What it deliberately does NOT do: construct events, know which event class an
 * aggregate emits, or carry any lifecycle. Event construction stays in each
 * aggregate. The trait offers only buffer plumbing:
 *
 *   recordThat()        append an event the aggregate built
 *   mapRecordedEvents() rewrite buffered events (used to backfill a created
 *                       event with a generated id, and to coalesce updates) —
 *                       the mapper is supplied by the aggregate, so the trait
 *                       never constructs anything
 *
 * @see AggregateRoot
 */
trait RecordsDomainEvents
{
    /**
     * @var list<EventInterface>
     */
    private array $recordedEvents = [];

    /**
     * @return list<EventInterface>
     */
    public function releaseEvents(): array
    {
        $events               = $this->recordedEvents;
        $this->recordedEvents = [];

        return $events;
    }

    public function hasRecordedEvents(): bool
    {
        return $this->recordedEvents !== [];
    }

    /**
     * Records an event the aggregate has constructed.
     */
    protected function recordThat(EventInterface $event): void
    {
        $this->recordedEvents[] = $event;
    }

    /**
     * Rewrites each buffered event through a mapper supplied by the aggregate.
     *
     * Used for aggregate concerns that must touch already-recorded events
     * without the trait knowing any specifics — currently the coalescing of
     * consecutive update events. The mapper returns the event unchanged when it
     * does not apply.
     *
     * @param callable(EventInterface): EventInterface $mapper
     */
    protected function mapRecordedEvents(callable $mapper): void
    {
        foreach ($this->recordedEvents as $index => $event) {
            $this->recordedEvents[$index] = $mapper($event);
        }
    }

    /**
     * Stamps the real identifier onto every buffered event that still carries
     * the placeholder. Called by an aggregate's assignId(), immediately after
     * the id is set.
     *
     * EVERY EVENT, NOT THE CREATED ONE. Each aggregate used to do this itself,
     * naming its own `...Created` class and rebuilding it literally. That
     * rewrote the event someone had thought about and left every other kind
     * carrying a zero — an aggregate mutated before its first save published
     * `Updated`, `Deactivated` or a transition event with a placeholder id, and
     * nothing noticed. Applying the rule to the whole buffer, in one place, is
     * what turns "we remembered to fix the created event" into an invariant.
     *
     * The rule itself lives in AggregateIdBackfill: this trait owns the buffer,
     * not the shape of an event.
     */
    protected function backfillAggregateId(int $aggregateId): void
    {
        $this->mapRecordedEvents(
            static fn (EventInterface $event): EventInterface
                => AggregateIdBackfill::apply($event, $aggregateId)
        );
    }
}
