<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Event;

use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use Throwable;

/**
 * Synchronous, in-process event dispatcher.
 *
 * Two behaviours here are deliberate and load-bearing:
 *
 * 1. A listener that throws is logged and skipped; the exception never reaches
 *    the emitter. The originating use case has already committed, and a failing
 *    notification must not be reported to the user as a failed booking.
 *
 * 2. Every event is mirrored to a WordPress action named `awm_{event_name}`,
 *    carrying the scalar payload rather than the event object. Third-party
 *    integrators get the idiom they already know, and we avoid making our
 *    internal object graph a backwards-compatibility commitment (ADR-010).
 *
 * Dispatch is synchronous. If a listener performs a slow outbound HTTP call it
 * will delay the request — that is the specific pressure that will justify
 * introducing a queued implementation behind EventDispatcherInterface later.
 */
final class EventDispatcher implements EventDispatcherInterface
{
    /**
     * Listeners grouped by event class, each entry keyed by priority.
     *
     * @var array<class-string<EventInterface>, array<int, list<callable(EventInterface): void>>>
     */
    private array $listeners = [];

    /**
     * Event classes whose listener list has been sorted by priority.
     *
     * @var array<class-string<EventInterface>, true>
     */
    private array $sorted = [];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function listen(string $eventClass, callable $listener, int $priority = 10): void
    {
        $this->listeners[$eventClass][$priority][] = $listener;

        unset($this->sorted[$eventClass]);
    }

    public function dispatch(EventInterface $event): void
    {
        foreach ($this->listenersFor($event::class) as $listener) {
            try {
                $listener($event);
            } catch (Throwable $e) {
                // Swallowed by design — see the class docblock.
                $this->logger->error(
                    'Event listener failed.',
                    [
                        'event'     => $event::class,
                        'exception' => $e::class,
                        'message'   => $e->getMessage(),
                        'file'      => $e->getFile(),
                        'line'      => $e->getLine(),
                    ]
                );
            }
        }

        $this->mirrorToWordPress($event);
    }

    /**
     * Returns the listeners for an event class, in priority order.
     *
     * @param class-string<EventInterface> $eventClass
     *
     * @return list<callable(EventInterface): void>
     */
    private function listenersFor(string $eventClass): array
    {
        if (!isset($this->listeners[$eventClass])) {
            return [];
        }

        if (!isset($this->sorted[$eventClass])) {
            ksort($this->listeners[$eventClass]);
            $this->sorted[$eventClass] = true;
        }

        return array_merge(...array_values($this->listeners[$eventClass]));
    }

    /**
     * Fires the public WordPress action twin of the event.
     *
     * A third-party callback that throws is contained here for the same reason
     * our own listeners are: an integration fault must not corrupt our control
     * flow.
     */
    private function mirrorToWordPress(EventInterface $event): void
    {
        if (!function_exists('do_action')) {
            return;
        }

        try {
            do_action('awm_' . $event->name(), $event->payload(), $event);
        } catch (Throwable $e) {
            $this->logger->error(
                'Third-party listener on mirrored event action failed.',
                [
                    'action'    => 'awm_' . $event->name(),
                    'exception' => $e::class,
                    'message'   => $e->getMessage(),
                ]
            );
        }
    }
}
