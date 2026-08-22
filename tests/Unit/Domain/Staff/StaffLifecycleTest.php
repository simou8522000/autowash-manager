<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Staff;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Staff\Event\StaffActivated;
use AutoWashManager\Domain\Staff\Event\StaffCreated;
use AutoWashManager\Domain\Staff\Event\StaffDeactivated;
use AutoWashManager\Domain\Staff\Event\StaffUpdated;
use AutoWashManager\Domain\Staff\Staff;
use AutoWashManager\Domain\Staff\StaffId;
use AutoWashManager\Domain\Staff\StaffStatus;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Mutation behaviour, the activate/deactivate toggle, and event recording.
 *
 * @covers \AutoWashManager\Domain\Staff\Staff
 * @covers \AutoWashManager\Domain\Staff\StaffStatus
 */
final class StaffLifecycleTest extends TestCase
{
    private const BRANCH = 1;
    private const STAFF = 9;

    // ---------------------------------------------------------------------
    // Creation event
    // ---------------------------------------------------------------------

    public function testCreationRecordsExactlyOneCreatedEvent(): void
    {
        $staff = $this->newStaff();

        $this->assertTrue($staff->hasRecordedEvents());

        $events = $staff->releaseEvents();

        $this->assertCount(1, $events);
        $this->assertInstanceOf(StaffCreated::class, $events[0]);
    }

    public function testTheCreatedEventHoldsAZeroIdBeforePersistence(): void
    {
        $events  = $this->newStaff()->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(StaffCreated::class, $created);
        $this->assertSame(0, $created->staffId);
        $this->assertSame(self::BRANCH, $created->branchId);
    }

    public function testReleasingEventsClearsTheBuffer(): void
    {
        $staff = $this->newStaff();
        $staff->releaseEvents();

        $this->assertFalse($staff->hasRecordedEvents());
        $this->assertSame([], $staff->releaseEvents());
    }

    public function testTheCreatedEventNameAndPayloadAreStable(): void
    {
        $events  = $this->newStaff()->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(StaffCreated::class, $created);
        $this->assertSame('staff_created', $created->name());
        $this->assertSame(['staff_id' => 0, 'branch_id' => self::BRANCH], $created->payload());
    }

    public function testNoEventCarriesPersonalData(): void
    {
        // Names and phone numbers are personal data and this payload is mirrored
        // to a public WordPress action. Only identifiers may travel.
        $staff = $this->persisted();
        $staff->rename('Someone Else');
        $staff->changePhone($this->phone());
        $staff->deactivate();

        foreach ($staff->releaseEvents() as $event) {
            $encoded = json_encode($event->payload());

            $this->assertIsString($encoded);
            $this->assertStringNotContainsString('Someone Else', $encoded);
            $this->assertStringNotContainsString('966500000123', $encoded);
        }
    }

    // ---------------------------------------------------------------------
    // Rename
    // ---------------------------------------------------------------------

    public function testRenamingChangesTheNameAndRecordsAnUpdate(): void
    {
        $staff = $this->persisted();
        $staff->rename('Sara Al-Otaibi');

        $this->assertSame('Sara Al-Otaibi', $staff->fullName());

        $event = $this->singleEvent($staff);
        $this->assertInstanceOf(StaffUpdated::class, $event);
        $this->assertTrue($event->changed('full_name'));
    }

    public function testRenamingNormalisesTheNewName(): void
    {
        $staff = $this->persisted();
        $staff->rename('  Sara   Al-Otaibi  ');

        $this->assertSame('Sara Al-Otaibi', $staff->fullName());
    }

    public function testRenamingToTheSameNameIsANoOp(): void
    {
        $staff  = $this->persisted();
        $before = $staff->updatedAt();

        $staff->rename('Sara Ahmed');

        $this->assertFalse($staff->hasRecordedEvents());
        $this->assertSame($before->getTimestamp(), $staff->updatedAt()->getTimestamp());
    }

    public function testRenamingToAnEmptyNameIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->persisted()->rename('   ');
    }

    public function testTwoStaffMayShareAName(): void
    {
        // There is deliberately no uniqueness rule: two people called John Smith
        // is ordinary, and a system refusing the second would be wrong.
        $first  = $this->newStaff('John Smith');
        $second = $this->newStaff('John Smith');

        $this->assertSame($first->fullName(), $second->fullName());
    }

    // ---------------------------------------------------------------------
    // Phone
    // ---------------------------------------------------------------------

    public function testSettingAPhoneRecordsAnUpdate(): void
    {
        $staff = $this->persisted();
        $staff->changePhone($this->phone());

        $this->assertTrue($staff->hasPhone());

        $event = $this->singleEvent($staff);
        $this->assertInstanceOf(StaffUpdated::class, $event);
        $this->assertTrue($event->changed('phone'));
    }

    public function testClearingAPhoneIsARealChange(): void
    {
        $staff = $this->persisted(phone: $this->phone());
        $staff->changePhone(null);

        $this->assertNull($staff->phone());
        $this->assertFalse($staff->hasPhone());
        $this->assertTrue($staff->hasRecordedEvents());
    }

    public function testSettingTheSamePhoneIsANoOp(): void
    {
        $staff = $this->persisted(phone: $this->phone());
        $staff->changePhone($this->phone());

        $this->assertFalse($staff->hasRecordedEvents());
    }

    public function testClearingAnAbsentPhoneIsANoOp(): void
    {
        // null-to-null must not look like a change.
        $staff = $this->persisted();
        $staff->changePhone(null);

        $this->assertFalse($staff->hasRecordedEvents());
    }

    public function testChangingToADifferentPhoneIsARealChange(): void
    {
        $staff = $this->persisted(phone: $this->phone());
        $staff->changePhone($this->phone('+966500000999'));

        $this->assertTrue($staff->hasRecordedEvents());
        $this->assertTrue($staff->phone()->equals($this->phone('+966500000999')));
    }

    // ---------------------------------------------------------------------
    // Display order
    // ---------------------------------------------------------------------

    public function testChangingTheDisplayOrderRecordsAnUpdate(): void
    {
        $staff = $this->persisted();
        $staff->changeDisplayOrder(5);

        $this->assertSame(5, $staff->displayOrder());

        $event = $this->singleEvent($staff);
        $this->assertInstanceOf(StaffUpdated::class, $event);
        $this->assertTrue($event->changed('display_order'));
    }

    public function testSettingTheSameDisplayOrderIsANoOp(): void
    {
        $staff = $this->persisted();
        $staff->changeDisplayOrder(0);

        $this->assertFalse($staff->hasRecordedEvents());
    }

    public function testANegativeDisplayOrderIsRejectedOnChange(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->persisted()->changeDisplayOrder(-2);
    }

    // ---------------------------------------------------------------------
    // Activate / deactivate — an idempotent toggle
    // ---------------------------------------------------------------------

    public function testDeactivatingTakesThePersonOffTheRoster(): void
    {
        $staff = $this->persisted();
        $staff->deactivate();

        $this->assertSame(StaffStatus::Inactive, $staff->status());
        $this->assertFalse($staff->isActive());
        $this->assertInstanceOf(StaffDeactivated::class, $this->singleEvent($staff));
    }

    public function testActivatingReturnsThePersonToTheRoster(): void
    {
        $staff = $this->persisted();
        $staff->deactivate();
        $staff->releaseEvents();

        $staff->activate();

        $this->assertTrue($staff->isActive());
        $this->assertInstanceOf(StaffActivated::class, $this->singleEvent($staff));
    }

    public function testActivatingAnActiveMemberIsIdempotent(): void
    {
        $staff  = $this->persisted();
        $before = $staff->updatedAt();

        $staff->activate();

        $this->assertTrue($staff->isActive());
        $this->assertFalse($staff->hasRecordedEvents());
        $this->assertSame($before->getTimestamp(), $staff->updatedAt()->getTimestamp());
    }

    public function testDeactivatingAnInactiveMemberIsIdempotent(): void
    {
        $staff = $this->persisted();
        $staff->deactivate();
        $staff->releaseEvents();
        $before = $staff->updatedAt();

        $staff->deactivate();

        $this->assertFalse($staff->isActive());
        $this->assertFalse($staff->hasRecordedEvents());
        $this->assertSame($before->getTimestamp(), $staff->updatedAt()->getTimestamp());
    }

    public function testTheToggleCanBeCycledFreely(): void
    {
        // Unlike Booking, there is no terminal state and no illegal transition:
        // a rehire is just activate() again.
        $staff = $this->persisted();

        $staff->deactivate();
        $staff->activate();
        $staff->deactivate();
        $staff->activate();

        $this->assertTrue($staff->isActive());
        $this->assertCount(4, $staff->releaseEvents());
    }

    public function testAFormerStaffMemberCanStillBeEdited(): void
    {
        // Leaving is not a freeze: a correction to a former employee's record
        // must still be possible.
        $staff = $this->persisted();
        $staff->deactivate();
        $staff->releaseEvents();

        $staff->rename('Sara Al-Otaibi');
        $staff->changePhone($this->phone());

        $this->assertSame('Sara Al-Otaibi', $staff->fullName());
        $this->assertTrue($staff->hasPhone());
    }

    // ---------------------------------------------------------------------
    // Update coalescing and timestamps
    // ---------------------------------------------------------------------

    public function testConsecutiveDetailChangesCoalesceIntoOneEvent(): void
    {
        $staff = $this->persisted();

        $staff->rename('Sara Al-Otaibi');
        $staff->changePhone($this->phone());
        $staff->changeDisplayOrder(4);

        $events = $staff->releaseEvents();

        $this->assertCount(1, $events);

        $event = $events[0];
        $this->assertInstanceOf(StaffUpdated::class, $event);
        $this->assertTrue($event->changed('full_name'));
        $this->assertTrue($event->changed('phone'));
        $this->assertTrue($event->changed('display_order'));
    }

    public function testCoalescedFieldsAreNotDuplicated(): void
    {
        $staff = $this->persisted();

        $staff->changeDisplayOrder(4);
        $staff->changeDisplayOrder(7);

        $events = $staff->releaseEvents();
        $event  = $events[0];

        $this->assertInstanceOf(StaffUpdated::class, $event);
        $this->assertSame(['display_order'], $event->changedFields);
    }

    public function testAChangeAdvancesUpdatedAt(): void
    {
        $staff  = $this->persisted();
        $before = $staff->updatedAt();

        $staff->rename('Sara Al-Otaibi', new DateTimeImmutable('2026-08-02 10:00:00', new DateTimeZone('UTC')));

        $this->assertGreaterThan($before->getTimestamp(), $staff->updatedAt()->getTimestamp());
    }

    public function testCreatedAtNeverMoves(): void
    {
        $staff   = $this->persisted();
        $created = $staff->createdAt();

        $staff->rename('Sara Al-Otaibi', new DateTimeImmutable('2026-09-09 10:00:00', new DateTimeZone('UTC')));

        $this->assertSame($created->getTimestamp(), $staff->createdAt()->getTimestamp());
    }

    public function testEventsCarryTheIdentifiersOncePersisted(): void
    {
        $staff = $this->persisted();
        $staff->deactivate();

        $event = $this->singleEvent($staff);

        $this->assertInstanceOf(StaffDeactivated::class, $event);
        $this->assertSame(self::STAFF, $event->staffId);
        $this->assertSame(self::BRANCH, $event->branchId);
        $this->assertSame('staff_deactivated', $event->name());
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function phone(string $input = '+966500000123'): PhoneNumber
    {
        return PhoneNumber::fromInput($input);
    }

    private function singleEvent(Staff $staff): object
    {
        $events = $staff->releaseEvents();

        $this->assertCount(1, $events);

        return $events[0];
    }

    private function newStaff(string $name = 'Sara Ahmed'): Staff
    {
        return Staff::create(
            branchId: BranchId::fromInt(self::BRANCH),
            fullName: $name,
        );
    }

    /**
     * A persisted, active staff member with no buffered events, so each test
     * asserts only the events it causes.
     */
    private function persisted(?PhoneNumber $phone = null): Staff
    {
        $moment = new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC'));

        return Staff::reconstitute(
            id: StaffId::fromInt(self::STAFF),
            branchId: BranchId::fromInt(self::BRANCH),
            fullName: 'Sara Ahmed',
            phone: $phone,
            status: StaffStatus::Active,
            displayOrder: 0,
            role: null,
            commissionPct: 0,
            createdAt: $moment,
            updatedAt: $moment,
        );
    }
}
