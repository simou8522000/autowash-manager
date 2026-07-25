<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Shared\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;
use AutoWashManager\Domain\Shared\Event\AggregateIdBackfill;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use PHPUnit\Framework\TestCase;

// Fixtures are colocated with the test that drives them, matching
// MigrationRegistryTest: six small event shapes across six files would obscure
// rather than clarify.
// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses

/**
 * The rule that decides which value in a recorded event is the aggregate's own
 * placeholder id.
 *
 * These fixtures deliberately are NOT the project's real events. Testing the
 * rule against invented shapes is what proves it is a rule rather than a
 * description of the seven aggregates that happen to exist today — including the
 * shapes it must refuse.
 *
 * @covers \AutoWashManager\Domain\Shared\Event\AggregateIdBackfill
 */
final class AggregateIdBackfillTest extends TestCase
{
    // ---------------------------------------------------------------------
    // What is rewritten
    // ---------------------------------------------------------------------

    public function testThePlaceholderInTheFirstParameterIsReplaced(): void
    {
        $event = AggregateIdBackfill::apply(new FixtureCreated(0, 5), 42);

        $this->assertInstanceOf(FixtureCreated::class, $event);
        $this->assertSame(42, $event->thingId);
    }

    public function testEveryOtherValueIsCarriedThrough(): void
    {
        $event = AggregateIdBackfill::apply(new FixtureDetailed(0, 5, 'renamed', ['a', 'b']), 42);

        $this->assertInstanceOf(FixtureDetailed::class, $event);
        $this->assertSame(5, $event->branchId, 'A reference to another aggregate must not move.');
        $this->assertSame('renamed', $event->reason);
        $this->assertSame(['a', 'b'], $event->changedFields);
    }

    public function testTheRewriteProducesANewInstance(): void
    {
        // Events are readonly by design, so the placeholder cannot be patched in
        // place; rebuilding is what preserves that guarantee.
        $original = new FixtureCreated(0, 5);
        $rebuilt  = AggregateIdBackfill::apply($original, 42);

        $this->assertNotSame($original, $rebuilt);
        $this->assertSame(0, $original->thingId, 'The original must be untouched.');
    }

    public function testTheEventNameAndPayloadStayIntact(): void
    {
        $event = AggregateIdBackfill::apply(new FixtureCreated(0, 5), 42);

        $this->assertSame('fixture_created', $event->name());
        $this->assertSame(['thing_id' => 42, 'branch_id' => 5], $event->payload());
    }

    // ---------------------------------------------------------------------
    // What is left alone
    // ---------------------------------------------------------------------

    public function testAnEventThatAlreadyHasARealIdIsUntouched(): void
    {
        $original = new FixtureCreated(7, 5);

        $this->assertSame($original, AggregateIdBackfill::apply($original, 42));
    }

    public function testAReferenceToAnotherAggregateIsNeverRewritten(): void
    {
        // Only the FIRST parameter is eligible. Even if a later id could somehow
        // hold the placeholder, it is not this rule's business.
        $event = AggregateIdBackfill::apply(new FixtureCreated(0, 0), 42);

        $this->assertInstanceOf(FixtureCreated::class, $event);
        $this->assertSame(42, $event->thingId);
        $this->assertSame(0, $event->branchId);
    }

    public function testAnEventWhoseFirstParameterIsNotAnIntIsUntouched(): void
    {
        // Requirement: an event that genuinely has no aggregate id stays
        // explicit rather than being silently reshaped.
        $original = new FixtureWithoutId('something happened');

        $this->assertSame($original, AggregateIdBackfill::apply($original, 42));
    }

    public function testAnEventWithANullableFirstIntIsUntouched(): void
    {
        // A nullable id models "may legitimately be absent", which is a
        // different concept from "not assigned yet".
        $original = new FixtureNullableId(null, 5);

        $this->assertSame($original, AggregateIdBackfill::apply($original, 42));
    }

    public function testAnEventWithNoConstructorIsUntouched(): void
    {
        $original = new FixtureWithoutConstructor();

        $this->assertSame($original, AggregateIdBackfill::apply($original, 42));
    }

    public function testAnEventWhoseArgumentsCannotBeReadIsUntouched(): void
    {
        // A constructor argument that is not a promoted property cannot be read
        // back, so the event cannot be faithfully rebuilt. Refusing is safer
        // than rebuilding it with a guessed value.
        $original = new FixtureUnreadableArgument(0, 'private detail');

        $this->assertSame($original, AggregateIdBackfill::apply($original, 42));
    }

    // ---------------------------------------------------------------------
    // Idempotence
    // ---------------------------------------------------------------------

    public function testApplyingTwiceChangesNothingTheSecondTime(): void
    {
        $once  = AggregateIdBackfill::apply(new FixtureCreated(0, 5), 42);
        $twice = AggregateIdBackfill::apply($once, 99);

        $this->assertSame($once, $twice, 'A real id is never overwritten.');
    }

    public function testThePlaceholderIsZero(): void
    {
        // Zero is usable as the placeholder only because AbstractId refuses it,
        // so no real identifier can collide with it.
        $this->assertSame(0, AggregateIdBackfill::PLACEHOLDER);
    }
}

/**
 * Fixtures: the event shapes the rule must handle and refuse.
 */
final class FixtureCreated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $thingId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'fixture_created';
    }

    public function payload(): array
    {
        return ['thing_id' => $this->thingId, 'branch_id' => $this->branchId];
    }
}

final class FixtureDetailed extends AbstractDomainEvent
{
    /**
     * @param list<string> $changedFields
     */
    public function __construct(
        public readonly int $thingId,
        public readonly int $branchId,
        public readonly string $reason,
        public readonly array $changedFields,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'fixture_detailed';
    }

    public function payload(): array
    {
        return ['thing_id' => $this->thingId];
    }
}

final class FixtureWithoutId extends AbstractDomainEvent
{
    public function __construct(
        public readonly string $description,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'fixture_without_id';
    }

    public function payload(): array
    {
        return ['description' => $this->description];
    }
}

final class FixtureNullableId extends AbstractDomainEvent
{
    public function __construct(
        public readonly ?int $thingId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'fixture_nullable_id';
    }

    public function payload(): array
    {
        return ['thing_id' => $this->thingId];
    }
}

final class FixtureWithoutConstructor implements EventInterface
{
    public function name(): string
    {
        return 'fixture_without_constructor';
    }

    public function payload(): array
    {
        return [];
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}

final class FixtureUnreadableArgument extends AbstractDomainEvent
{
    /**
     * Stored under a different name than the constructor argument, so the
     * argument cannot be read back off the instance and the event cannot be
     * faithfully rebuilt.
     */
    private string $storedDetail;

    public function __construct(
        public readonly int $thingId,
        string $detail,
    ) {
        $this->storedDetail = $detail;

        parent::__construct();
    }

    public function name(): string
    {
        return 'fixture_unreadable_argument';
    }

    public function payload(): array
    {
        return ['thing_id' => $this->thingId, 'detail' => $this->storedDetail];
    }
}
