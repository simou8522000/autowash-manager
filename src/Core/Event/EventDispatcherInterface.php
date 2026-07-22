<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Event;

/**
 * Contract for dispatching domain events to their listeners.
 *
 * Consumers depend on this interface rather than a concrete dispatcher, which is
 * what allows the transactional and queued implementations to be substituted
 * without touching a single emitter.
 */
interface EventDispatcherInterface
{
    /**
     * Dispatches an event to every registered listener.
     *
     * Implementations must guarantee that a listener throwing an exception never
     * propagates to the caller. A failed notification must not roll back a
     * successful booking.
     */
    public function dispatch(EventInterface $event): void;

    /**
     * Registers a listener for a given event class.
     *
     * @param class-string<EventInterface>   $eventClass
     * @param callable(EventInterface): void $listener
     * @param int                            $priority   Lower runs earlier.
     */
    public function listen(string $eventClass, callable $listener, int $priority = 10): void;
}
