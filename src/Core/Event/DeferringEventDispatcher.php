<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Event;

use AutoWashManager\Domain\Shared\Event\EventInterface;

/**
 * Decorator that buffers events while a database transaction is open.
 *
 * This class is the mechanism behind the mandatory rule in ADR-010: an event
 * must never be dispatched for a transaction that has not committed
 * successfully.
 *
 * The failure it prevents is concrete and severe. Consider a booking created
 * inside a transaction that later rolls back. If BookingCreated dispatched
 * immediately, the customer would receive a WhatsApp confirmation for an
 * appointment that does not exist, and staff would be notified of work that was
 * never scheduled. The message cannot be recalled. Buffering until commit makes
 * that outcome structurally impossible rather than merely unlikely.
 *
 * Deferral is depth-counted so that nested transactions behave correctly: events
 * flush only when the outermost transaction commits.
 *
 * @see \AutoWashManager\Database\Transaction\TransactionManager
 */
final class DeferringEventDispatcher implements EventDispatcherInterface
{
    /**
     * Events awaiting the commit of the current transaction.
     *
     * @var list<EventInterface>
     */
    private array $buffer = [];

    /**
     * Nesting depth of open transactions. Zero means dispatch immediately.
     */
    private int $depth = 0;

    public function __construct(
        private readonly EventDispatcherInterface $inner,
    ) {
    }

    public function listen(string $eventClass, callable $listener, int $priority = 10): void
    {
        $this->inner->listen($eventClass, $listener, $priority);
    }

    public function dispatch(EventInterface $event): void
    {
        if ($this->depth > 0) {
            $this->buffer[] = $event;

            return;
        }

        $this->inner->dispatch($event);
    }

    /**
     * Begins buffering. Called by the transaction manager on transaction start.
     */
    public function beginDeferring(): void
    {
        ++$this->depth;
    }

    /**
     * Releases buffered events once the outermost transaction has committed.
     *
     * The buffer is cleared before dispatch so that an event emitted by a
     * listener is dispatched immediately rather than silently re-queued.
     */
    public function flush(): void
    {
        if ($this->depth > 0) {
            --$this->depth;
        }

        if ($this->depth > 0 || $this->buffer === []) {
            return;
        }

        $events       = $this->buffer;
        $this->buffer = [];

        foreach ($events as $event) {
            $this->inner->dispatch($event);
        }
    }

    /**
     * Discards buffered events after a rollback.
     *
     * The transaction did not happen, so neither did its events.
     */
    public function discard(): void
    {
        if ($this->depth > 0) {
            --$this->depth;
        }

        if ($this->depth === 0) {
            $this->buffer = [];
        }
    }

    /**
     * Number of events currently buffered. Exposed for tests and diagnostics.
     */
    public function pendingCount(): int
    {
        return count($this->buffer);
    }
}
