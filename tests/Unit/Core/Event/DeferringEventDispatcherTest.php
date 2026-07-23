<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Core\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;
use AutoWashManager\Core\Event\DeferringEventDispatcher;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use PHPUnit\Framework\TestCase;

// The recording double and the test event are colocated with the only test
// that uses them.
// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses

/**
 * Verifies the post-commit dispatch guarantee mandated by ADR-010.
 *
 * The scenario these tests protect against is concrete: a booking created inside
 * a transaction that later rolls back must not produce a WhatsApp confirmation.
 * A customer holding a message about an appointment that does not exist is a
 * defect that cannot be undone once the message has been sent.
 *
 * @covers \AutoWashManager\Core\Event\DeferringEventDispatcher
 */
final class DeferringEventDispatcherTest extends TestCase
{
    private RecordingDispatcher $inner;

    private DeferringEventDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->inner      = new RecordingDispatcher();
        $this->dispatcher = new DeferringEventDispatcher($this->inner);
    }

    public function testDispatchesImmediatelyOutsideATransaction(): void
    {
        $this->dispatcher->dispatch(new TestEvent('one'));

        $this->assertCount(1, $this->inner->dispatched);
    }

    public function testBuffersWhileDeferring(): void
    {
        $this->dispatcher->beginDeferring();

        $this->dispatcher->dispatch(new TestEvent('one'));
        $this->dispatcher->dispatch(new TestEvent('two'));

        $this->assertSame([], $this->inner->dispatched, 'Nothing may dispatch before commit.');
        $this->assertSame(2, $this->dispatcher->pendingCount());
    }

    public function testFlushReleasesBufferedEventsInOrder(): void
    {
        $this->dispatcher->beginDeferring();
        $this->dispatcher->dispatch(new TestEvent('one'));
        $this->dispatcher->dispatch(new TestEvent('two'));

        $this->dispatcher->flush();

        $this->assertCount(2, $this->inner->dispatched);
        $this->assertSame('one', $this->inner->dispatched[0]->id);
        $this->assertSame('two', $this->inner->dispatched[1]->id);
        $this->assertSame(0, $this->dispatcher->pendingCount());
    }

    /**
     * The central guarantee: a rolled-back transaction emits nothing.
     */
    public function testDiscardDropsBufferedEvents(): void
    {
        $this->dispatcher->beginDeferring();
        $this->dispatcher->dispatch(new TestEvent('one'));

        $this->dispatcher->discard();

        $this->assertSame([], $this->inner->dispatched);
        $this->assertSame(0, $this->dispatcher->pendingCount());
    }

    public function testNestedTransactionsFlushOnlyAtTheOutermostCommit(): void
    {
        $this->dispatcher->beginDeferring();
        $this->dispatcher->dispatch(new TestEvent('outer'));

        $this->dispatcher->beginDeferring();
        $this->dispatcher->dispatch(new TestEvent('inner'));

        $this->dispatcher->flush();

        $this->assertSame(
            [],
            $this->inner->dispatched,
            'An inner commit must not release events while an outer transaction is open.'
        );

        $this->dispatcher->flush();

        $this->assertCount(2, $this->inner->dispatched);
    }

    public function testInnerRollbackStillDiscardsEverythingAtTheOuterLevel(): void
    {
        $this->dispatcher->beginDeferring();
        $this->dispatcher->dispatch(new TestEvent('outer'));

        $this->dispatcher->beginDeferring();
        $this->dispatcher->dispatch(new TestEvent('inner'));
        $this->dispatcher->discard();

        $this->dispatcher->discard();

        $this->assertSame([], $this->inner->dispatched);
    }

    public function testResumesImmediateDispatchAfterFlush(): void
    {
        $this->dispatcher->beginDeferring();
        $this->dispatcher->flush();

        $this->dispatcher->dispatch(new TestEvent('after'));

        $this->assertCount(1, $this->inner->dispatched);
    }

    public function testListenerRegistrationIsForwardedToTheInnerDispatcher(): void
    {
        $listener = static function (EventInterface $event): void {
        };

        $this->dispatcher->listen(TestEvent::class, $listener, 5);

        $this->assertSame(
            [[TestEvent::class, 5]],
            $this->inner->listeners,
            'The decorator must not swallow listener registrations.'
        );
    }
}

/**
 * Test double recording what reached the inner dispatcher.
 */
final class RecordingDispatcher implements EventDispatcherInterface
{
    /** @var list<TestEvent> */
    public array $dispatched = [];

    /** @var list<array{0: string, 1: int}> */
    public array $listeners = [];

    public function dispatch(EventInterface $event): void
    {
        /** @var TestEvent $event */
        $this->dispatched[] = $event;
    }

    public function listen(string $eventClass, callable $listener, int $priority = 10): void
    {
        $this->listeners[] = [$eventClass, $priority];
    }
}

/**
 * Minimal event used by these tests.
 */
final class TestEvent extends AbstractDomainEvent
{
    public function __construct(public readonly string $id)
    {
        parent::__construct();
    }

    public function name(): string
    {
        return 'test_event';
    }

    public function payload(): array
    {
        return ['id' => $this->id];
    }
}
