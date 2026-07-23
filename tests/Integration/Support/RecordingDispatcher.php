<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Support;

use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Domain\Shared\Event\EventInterface;

/**
 * Captures dispatched events so a test can assert what the repository emitted.
 *
 * Real dispatch would also work, but capturing keeps the assertions direct: the
 * concern under test is that the repository releases the right events after a
 * successful write, not what any listener does with them.
 */
final class RecordingDispatcher implements EventDispatcherInterface
{
    /** @var list<EventInterface> */
    public array $dispatched = [];

    public function dispatch(EventInterface $event): void
    {
        $this->dispatched[] = $event;
    }

    public function listen(string $eventClass, callable $listener, int $priority = 10): void
    {
        // Not exercised by these tests.
    }

    /**
     * @return list<class-string>
     */
    public function dispatchedClasses(): array
    {
        return array_map(static fn (EventInterface $e): string => $e::class, $this->dispatched);
    }
}
