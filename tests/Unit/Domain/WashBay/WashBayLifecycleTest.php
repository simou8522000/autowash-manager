<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\WashBay;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\WashBay\Event\WashBayActivated;
use AutoWashManager\Domain\WashBay\Event\WashBayCreated;
use AutoWashManager\Domain\WashBay\Event\WashBayDeactivated;
use AutoWashManager\Domain\WashBay\Event\WashBayUpdated;
use AutoWashManager\Domain\WashBay\WashBay;
use AutoWashManager\Domain\WashBay\WashBayId;
use AutoWashManager\Domain\WashBay\WashBayStatus;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Mutation behaviour, the activate/deactivate toggle, and event recording.
 *
 * @covers \AutoWashManager\Domain\WashBay\WashBay
 * @covers \AutoWashManager\Domain\WashBay\WashBayStatus
 */
final class WashBayLifecycleTest extends TestCase
{
    private const BRANCH = 1;
    private const BAY = 9;

    // ---------------------------------------------------------------------
    // Creation event
    // ---------------------------------------------------------------------

    public function testCreationRecordsExactlyOneCreatedEvent(): void
    {
        $bay = $this->newBay();

        $this->assertTrue($bay->hasRecordedEvents());

        $events = $bay->releaseEvents();

        $this->assertCount(1, $events);
        $this->assertInstanceOf(WashBayCreated::class, $events[0]);
    }

    public function testTheCreatedEventHoldsAZeroIdBeforePersistence(): void
    {
        $events  = $this->newBay()->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(WashBayCreated::class, $created);
        $this->assertSame(0, $created->washBayId);
        $this->assertSame(self::BRANCH, $created->branchId);
    }

    public function testReleasingEventsClearsTheBuffer(): void
    {
        $bay = $this->newBay();
        $bay->releaseEvents();

        $this->assertFalse($bay->hasRecordedEvents());
        $this->assertSame([], $bay->releaseEvents());
    }

    public function testTheCreatedEventNameAndPayloadAreStable(): void
    {
        $events  = $this->newBay()->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(WashBayCreated::class, $created);
        $this->assertSame('wash_bay_created', $created->name());
        $this->assertSame(['wash_bay_id' => 0, 'branch_id' => self::BRANCH], $created->payload());
    }

    public function testNoEventCarriesTheLabel(): void
    {
        // Payloads are mirrored to a public WordPress action and carry
        // identifiers only, so a listener can never act on a stale label.
        $bay = $this->persisted();
        $bay->rename('Detailing Pit');
        $bay->deactivate();

        foreach ($bay->releaseEvents() as $event) {
            $encoded = json_encode($event->payload());

            $this->assertIsString($encoded);
            $this->assertStringNotContainsString('Detailing Pit', $encoded);
        }
    }

    // ---------------------------------------------------------------------
    // Rename
    // ---------------------------------------------------------------------

    public function testRenamingChangesTheLabelAndRecordsAnUpdate(): void
    {
        $bay = $this->persisted();
        $bay->rename('Tunnel');

        $this->assertSame('Tunnel', $bay->name());

        $event = $this->singleEvent($bay);
        $this->assertInstanceOf(WashBayUpdated::class, $event);
        $this->assertTrue($event->changed('name'));
    }

    public function testRenamingNormalisesTheNewLabel(): void
    {
        $bay = $this->persisted();
        $bay->rename('  Bay   4  ');

        $this->assertSame('Bay 4', $bay->name());
    }

    public function testRenamingToTheSameLabelIsANoOp(): void
    {
        $bay    = $this->persisted();
        $before = $bay->updatedAt();

        $bay->rename('Bay 1');

        $this->assertFalse($bay->hasRecordedEvents());
        $this->assertSame($before->getTimestamp(), $bay->updatedAt()->getTimestamp());
    }

    public function testRenamingToAnEmptyLabelIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->persisted()->rename('   ');
    }

    public function testTheAggregateCannotSeeADuplicateLabel(): void
    {
        // Uniqueness among ACTIVE bays is real, but it is a cross-aggregate rule:
        // a bay cannot load its siblings, so the application layer enforces it via
        // activeNameExists(). Two instances constructed here must not object.
        $first  = $this->newBay('Bay 1');
        $second = $this->newBay('Bay 1');

        $this->assertSame($first->name(), $second->name());
    }

    // ---------------------------------------------------------------------
    // Display order
    // ---------------------------------------------------------------------

    public function testChangingTheDisplayOrderRecordsAnUpdate(): void
    {
        $bay = $this->persisted();
        $bay->changeDisplayOrder(5);

        $this->assertSame(5, $bay->displayOrder());

        $event = $this->singleEvent($bay);
        $this->assertInstanceOf(WashBayUpdated::class, $event);
        $this->assertTrue($event->changed('display_order'));
    }

    public function testSettingTheSameDisplayOrderIsANoOp(): void
    {
        $bay = $this->persisted();
        $bay->changeDisplayOrder(0);

        $this->assertFalse($bay->hasRecordedEvents());
    }

    public function testANegativeDisplayOrderIsRejectedOnChange(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->persisted()->changeDisplayOrder(-2);
    }

    // ---------------------------------------------------------------------
    // Activate / deactivate — an idempotent toggle
    // ---------------------------------------------------------------------

    public function testDeactivatingRemovesTheBayFromCapacity(): void
    {
        $bay = $this->persisted();
        $bay->deactivate();

        $this->assertSame(WashBayStatus::Inactive, $bay->status());
        $this->assertFalse($bay->isActive());
        $this->assertInstanceOf(WashBayDeactivated::class, $this->singleEvent($bay));
    }

    public function testActivatingReturnsTheBayToCapacity(): void
    {
        $bay = $this->persisted();
        $bay->deactivate();
        $bay->releaseEvents();

        $bay->activate();

        $this->assertTrue($bay->isActive());
        $this->assertInstanceOf(WashBayActivated::class, $this->singleEvent($bay));
    }

    public function testActivatingAnActiveBayIsIdempotent(): void
    {
        $bay    = $this->persisted();
        $before = $bay->updatedAt();

        $bay->activate();

        $this->assertTrue($bay->isActive());
        $this->assertFalse($bay->hasRecordedEvents());
        $this->assertSame($before->getTimestamp(), $bay->updatedAt()->getTimestamp());
    }

    public function testDeactivatingAnInactiveBayIsIdempotent(): void
    {
        $bay = $this->persisted();
        $bay->deactivate();
        $bay->releaseEvents();
        $before = $bay->updatedAt();

        $bay->deactivate();

        $this->assertFalse($bay->isActive());
        $this->assertFalse($bay->hasRecordedEvents());
        $this->assertSame($before->getTimestamp(), $bay->updatedAt()->getTimestamp());
    }

    public function testTheToggleCanBeCycledFreely(): void
    {
        // Unlike Booking, there is no terminal state and no illegal transition:
        // a refurbished bay coming back is just activate() again.
        $bay = $this->persisted();

        $bay->deactivate();
        $bay->activate();
        $bay->deactivate();
        $bay->activate();

        $this->assertTrue($bay->isActive());
        $this->assertCount(4, $bay->releaseEvents());
    }

    public function testADecommissionedBayCanStillBeEdited(): void
    {
        // Going out of service is not a freeze: correcting a retired bay's label
        // must still be possible.
        $bay = $this->persisted();
        $bay->deactivate();
        $bay->releaseEvents();

        $bay->rename('Old Bay 1');
        $bay->changeDisplayOrder(99);

        $this->assertSame('Old Bay 1', $bay->name());
        $this->assertSame(99, $bay->displayOrder());
    }

    // ---------------------------------------------------------------------
    // Update coalescing and timestamps
    // ---------------------------------------------------------------------

    public function testConsecutiveDetailChangesCoalesceIntoOneEvent(): void
    {
        $bay = $this->persisted();

        $bay->rename('Tunnel');
        $bay->changeDisplayOrder(4);

        $events = $bay->releaseEvents();

        $this->assertCount(1, $events);

        $event = $events[0];
        $this->assertInstanceOf(WashBayUpdated::class, $event);
        $this->assertTrue($event->changed('name'));
        $this->assertTrue($event->changed('display_order'));
    }

    public function testCoalescedFieldsAreNotDuplicated(): void
    {
        $bay = $this->persisted();

        $bay->changeDisplayOrder(4);
        $bay->changeDisplayOrder(7);

        $events = $bay->releaseEvents();
        $event  = $events[0];

        $this->assertInstanceOf(WashBayUpdated::class, $event);
        $this->assertSame(['display_order'], $event->changedFields);
    }

    public function testAChangeAdvancesUpdatedAt(): void
    {
        $bay    = $this->persisted();
        $before = $bay->updatedAt();

        $bay->rename('Tunnel', new DateTimeImmutable('2026-08-02 10:00:00', new DateTimeZone('UTC')));

        $this->assertGreaterThan($before->getTimestamp(), $bay->updatedAt()->getTimestamp());
    }

    public function testCreatedAtNeverMoves(): void
    {
        $bay     = $this->persisted();
        $created = $bay->createdAt();

        $bay->rename('Tunnel', new DateTimeImmutable('2026-09-09 10:00:00', new DateTimeZone('UTC')));

        $this->assertSame($created->getTimestamp(), $bay->createdAt()->getTimestamp());
    }

    public function testEventsCarryTheIdentifiersOncePersisted(): void
    {
        $bay = $this->persisted();
        $bay->deactivate();

        $event = $this->singleEvent($bay);

        $this->assertInstanceOf(WashBayDeactivated::class, $event);
        $this->assertSame(self::BAY, $event->washBayId);
        $this->assertSame(self::BRANCH, $event->branchId);
        $this->assertSame('wash_bay_deactivated', $event->name());
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function singleEvent(WashBay $bay): object
    {
        $events = $bay->releaseEvents();

        $this->assertCount(1, $events);

        return $events[0];
    }

    private function newBay(string $name = 'Bay 1'): WashBay
    {
        return WashBay::create(
            branchId: BranchId::fromInt(self::BRANCH),
            name: $name,
        );
    }

    /**
     * A persisted, active bay with no buffered events, so each test asserts only
     * the events it causes.
     */
    private function persisted(): WashBay
    {
        $moment = new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC'));

        return WashBay::reconstitute(
            id: WashBayId::fromInt(self::BAY),
            branchId: BranchId::fromInt(self::BRANCH),
            name: 'Bay 1',
            status: WashBayStatus::Active,
            displayOrder: 0,
            createdAt: $moment,
            updatedAt: $moment,
        );
    }
}
