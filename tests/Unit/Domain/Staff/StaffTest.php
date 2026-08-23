<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Staff;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Staff\Event\StaffCreated;
use AutoWashManager\Domain\Staff\Staff;
use AutoWashManager\Domain\Staff\StaffId;
use AutoWashManager\Domain\Staff\StaffStatus;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Creation, validation, normalisation, identity and reconstitution.
 *
 * Mutation behaviour and events live in StaffLifecycleTest.
 *
 * @covers \AutoWashManager\Domain\Staff\Staff
 */
final class StaffTest extends TestCase
{
    private const BRANCH = 1;

    // ---------------------------------------------------------------------
    // Creation
    // ---------------------------------------------------------------------

    public function testANewStaffMemberIsActiveAndNotPersisted(): void
    {
        $staff = $this->newStaff();

        $this->assertSame(StaffStatus::Active, $staff->status());
        $this->assertTrue($staff->isActive());
        $this->assertFalse($staff->isPersisted());
        $this->assertNull($staff->id());
    }

    public function testTheGivenFieldsAreExposed(): void
    {
        $staff = $this->newStaff(name: 'Sara Ahmed', displayOrder: 3);

        $this->assertSame(self::BRANCH, $staff->branchId()->toInt());
        $this->assertSame('Sara Ahmed', $staff->fullName());
        $this->assertSame(3, $staff->displayOrder());
    }

    public function testDisplayOrderDefaultsToZero(): void
    {
        $this->assertSame(0, $this->newStaff()->displayOrder());
    }

    public function testTimestampsAreSetAndEqualOnCreation(): void
    {
        $now   = new DateTimeImmutable('2026-07-24 12:00:00', new DateTimeZone('UTC'));
        $staff = $this->newStaff(now: $now);

        $this->assertSame($now->getTimestamp(), $staff->createdAt()->getTimestamp());
        $this->assertSame($now->getTimestamp(), $staff->updatedAt()->getTimestamp());
        $this->assertSame('UTC', $staff->createdAt()->getTimezone()->getName());
    }

    public function testATimestampInAnotherTimezoneIsStoredAsUtc(): void
    {
        $staff = $this->newStaff(
            now: new DateTimeImmutable('2026-07-24 15:00:00', new DateTimeZone('Asia/Riyadh'))
        );

        $this->assertSame('2026-07-24T12:00:00+00:00', $staff->createdAt()->format(DATE_ATOM));
    }

    // ---------------------------------------------------------------------
    // Name normalisation
    // ---------------------------------------------------------------------

    public function testTheNameIsTrimmedAndInnerWhitespaceCollapsed(): void
    {
        $this->assertSame('Sara Ahmed', $this->newStaff(name: "  Sara \n  Ahmed  ")->fullName());
    }

    public function testAnOverlongNameIsCapped(): void
    {
        $this->assertSame(150, mb_strlen($this->newStaff(name: str_repeat('a', 200))->fullName()));
    }

    public function testAnEmptyNameIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('must not be empty');

        $this->newStaff(name: '   ');
    }

    public function testAWhitespaceOnlyNameIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->newStaff(name: "\n\t ");
    }

    public function testANonLatinNameIsPreserved(): void
    {
        // Names are mb_-handled throughout; a branch in Jeddah will have them.
        $staff = $this->newStaff(name: 'سارة أحمد');

        $this->assertSame('سارة أحمد', $staff->fullName());
    }

    // ---------------------------------------------------------------------
    // Phone
    // ---------------------------------------------------------------------

    public function testThePhoneIsOptional(): void
    {
        $staff = $this->newStaff();

        $this->assertNull($staff->phone());
        $this->assertFalse($staff->hasPhone());
    }

    public function testAPhoneIsExposedWhenGiven(): void
    {
        $staff = $this->newStaff(phone: $this->phone());

        $this->assertNotNull($staff->phone());
        $this->assertTrue($staff->hasPhone());
        $this->assertTrue($staff->phone()->equals($this->phone()));
    }

    // ---------------------------------------------------------------------
    // Display order validation
    // ---------------------------------------------------------------------

    public function testANegativeDisplayOrderIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('must not be negative');

        $this->newStaff(displayOrder: -1);
    }

    public function testAZeroDisplayOrderIsAccepted(): void
    {
        $this->assertSame(0, $this->newStaff(displayOrder: 0)->displayOrder());
    }

    // ---------------------------------------------------------------------
    // Role and commission
    // ---------------------------------------------------------------------

    public function testRoleAndCommissionAreStored(): void
    {
        $staff = Staff::create(
            branchId: BranchId::fromInt(self::BRANCH),
            fullName: 'Omar',
            role: '  Detailer  ',
            commissionPct: 12,
        );

        $this->assertSame('Detailer', $staff->role());
        $this->assertSame(12, $staff->commissionPct());
    }

    public function testRoleAndCommissionDefaultToNoneAndZero(): void
    {
        $staff = $this->newStaff();

        $this->assertNull($staff->role());
        $this->assertSame(0, $staff->commissionPct());
    }

    public function testABlankRoleIsStoredAsNull(): void
    {
        $staff = Staff::create(branchId: BranchId::fromInt(self::BRANCH), fullName: 'Omar', role: '   ');

        $this->assertNull($staff->role());
    }

    public function testCommissionOutsideTheRangeIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        Staff::create(branchId: BranchId::fromInt(self::BRANCH), fullName: 'Omar', commissionPct: 150);
    }

    public function testANegativeCommissionIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        Staff::create(branchId: BranchId::fromInt(self::BRANCH), fullName: 'Omar', commissionPct: -1);
    }

    // ---------------------------------------------------------------------
    // Identity
    // ---------------------------------------------------------------------

    public function testRequireIdThrowsBeforePersistence(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('has not been persisted');

        $this->newStaff()->requireId();
    }

    public function testAssignIdMakesTheRecordPersisted(): void
    {
        $staff = $this->newStaff();
        $staff->assignId(StaffId::fromInt(77));

        $this->assertTrue($staff->isPersisted());
        $this->assertSame(77, $staff->requireId()->toInt());
    }

    public function testAnIdentifierCannotBeReassigned(): void
    {
        $staff = $this->newStaff();
        $staff->assignId(StaffId::fromInt(1));

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('cannot be reassigned');

        $staff->assignId(StaffId::fromInt(2));
    }

    public function testAssignIdBackfillsTheCreatedEvent(): void
    {
        $staff = $this->newStaff();
        $staff->assignId(StaffId::fromInt(42));

        $events  = $staff->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(StaffCreated::class, $created);
        $this->assertSame(42, $created->staffId);
        $this->assertSame(self::BRANCH, $created->branchId, 'Backfill must preserve the branch.');
    }

    // ---------------------------------------------------------------------
    // Scope guards — what this aggregate deliberately does not do
    // ---------------------------------------------------------------------

    public function testThereIsNoWayToChangeTheBranch(): void
    {
        // Structural, not behavioural: the absence of a mutator is the guarantee.
        $this->assertFalse(method_exists(Staff::class, 'changeBranch'));
        $this->assertFalse(method_exists(Staff::class, 'transferToBranch'));
        $this->assertFalse(method_exists(Staff::class, 'setBranchId'));
    }

    public function testThereIsNoDeleteOnTheAggregate(): void
    {
        $this->assertFalse(method_exists(Staff::class, 'delete'), 'A leaver is deactivated (ADR-018).');
    }

    public function testTheAggregateCarriesNoSchedulingOrEmploymentConcerns(): void
    {
        // These belong to future modules. If one of these ever appears here, the
        // aggregate has started absorbing a lifecycle that is not its own.
        foreach (
            [
                'assignShift', 'setWorkingHours', 'addSkill', 'grantPermission',
                'setSalary', 'linkUserAccount', 'isAvailableAt',
            ] as $method
        ) {
            $this->assertFalse(
                method_exists(Staff::class, $method),
                sprintf('%s() belongs to a later module, not the Staff roster aggregate.', $method)
            );
        }
    }

    // ---------------------------------------------------------------------
    // Reconstitution
    // ---------------------------------------------------------------------

    public function testReconstituteRecordsNoEvents(): void
    {
        $staff = $this->reconstituted();

        $this->assertFalse($staff->hasRecordedEvents());
        $this->assertSame([], $staff->releaseEvents());
    }

    public function testReconstitutePreservesEveryField(): void
    {
        $created = new DateTimeImmutable('2026-01-01 08:00:00', new DateTimeZone('UTC'));
        $updated = new DateTimeImmutable('2026-02-02 09:30:00', new DateTimeZone('UTC'));

        $staff = $this->reconstituted(
            status: StaffStatus::Inactive,
            createdAt: $created,
            updatedAt: $updated,
        );

        $this->assertSame(9, $staff->requireId()->toInt());
        $this->assertSame(StaffStatus::Inactive, $staff->status());
        $this->assertFalse($staff->isActive());
        $this->assertSame($created->getTimestamp(), $staff->createdAt()->getTimestamp());
        $this->assertSame($updated->getTimestamp(), $staff->updatedAt()->getTimestamp());
    }

    public function testAReconstitutedRecordCannotBeAssignedANewId(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->reconstituted()->assignId(StaffId::fromInt(123));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function phone(string $input = '+966500000123'): PhoneNumber
    {
        return PhoneNumber::fromInput($input);
    }

    private function newStaff(
        string $name = 'Sara Ahmed',
        ?PhoneNumber $phone = null,
        int $displayOrder = 0,
        ?DateTimeImmutable $now = null,
    ): Staff {
        return Staff::create(
            branchId: BranchId::fromInt(self::BRANCH),
            fullName: $name,
            phone: $phone,
            displayOrder: $displayOrder,
            now: $now,
        );
    }

    private function reconstituted(
        StaffStatus $status = StaffStatus::Active,
        ?DateTimeImmutable $createdAt = null,
        ?DateTimeImmutable $updatedAt = null,
    ): Staff {
        $moment = new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC'));

        return Staff::reconstitute(
            id: StaffId::fromInt(9),
            branchId: BranchId::fromInt(self::BRANCH),
            fullName: 'Sara Ahmed',
            phone: null,
            status: $status,
            displayOrder: 0,
            role: null,
            commissionPct: 0,
            createdAt: $createdAt ?? $moment,
            updatedAt: $updatedAt ?? $moment,
        );
    }
}
