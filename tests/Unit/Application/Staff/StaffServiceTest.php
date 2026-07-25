<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Staff;

use AutoWashManager\Application\Staff\Command\ActivateStaff;
use AutoWashManager\Application\Staff\Command\CreateStaff;
use AutoWashManager\Application\Staff\Command\DeactivateStaff;
use AutoWashManager\Application\Staff\Command\ReorderStaff;
use AutoWashManager\Application\Staff\Command\UpdateStaffDetails;
use AutoWashManager\Application\Staff\Exception\StaffValidationException;
use AutoWashManager\Application\Staff\StaffService;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Shared\Timezone;
use AutoWashManager\Domain\Staff\Event\StaffActivated;
use AutoWashManager\Domain\Staff\Event\StaffCreated;
use AutoWashManager\Domain\Staff\Event\StaffDeactivated;
use AutoWashManager\Domain\Staff\Event\StaffUpdated;
use AutoWashManager\Domain\Staff\Exception\StaffNotFoundException;
use AutoWashManager\Domain\Staff\StaffId;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeBranchRepository;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use AutoWashManager\Tests\Unit\Application\Staff\Support\FakeStaffRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The application service's own responsibilities: the branch rules, roster
 * ownership on reorder, and transaction boundaries.
 *
 * Aggregate-internal rules are NOT re-tested here — they belong to the Domain
 * suite. What is asserted is that the service delegates to the aggregate and
 * neither duplicates nor bypasses it.
 *
 * @covers \AutoWashManager\Application\Staff\StaffService
 * @covers \AutoWashManager\Application\Staff\Exception\StaffValidationException
 */
final class StaffServiceTest extends TestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;

    private StaffService $service;
    private FakeStaffRepository $staff;
    private FakeBranchRepository $branches;
    private FakeTransaction $transaction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transaction = new FakeTransaction();
        $this->staff       = new FakeStaffRepository($this->transaction);
        $this->branches    = new FakeBranchRepository();

        $this->branches->add($this->branch(self::BRANCH));

        $this->service = new StaffService(
            $this->staff,
            $this->branches,
            $this->transaction,
        );
    }

    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    public function testCreateReturnsTheAssignedIdentifier(): void
    {
        $this->assertSame(1, $this->service->create($this->createCommand())->toInt());
    }

    public function testCreatePersistsAnActiveStaffMember(): void
    {
        $id    = $this->service->create($this->createCommand());
        $staff = $this->staff->get($id);

        $this->assertSame('Sara Ahmed', $staff->fullName());
        $this->assertSame(self::BRANCH, $staff->branchId()->toInt());
        $this->assertTrue($staff->isActive());
    }

    public function testCreateCarriesTheOptionalPhoneAndOrder(): void
    {
        $id = $this->service->create(new CreateStaff(
            branchId: BranchId::fromInt(self::BRANCH),
            fullName: 'Sara Ahmed',
            phone: $this->phone(),
            displayOrder: 4,
        ));

        $staff = $this->staff->get($id);

        $this->assertTrue($staff->hasPhone());
        $this->assertSame(4, $staff->displayOrder());
    }

    public function testCreateWorksWithoutAPhone(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->assertFalse($this->staff->get($id)->hasPhone());
    }

    public function testCreateReleasesTheCreatedEventWithTheAssignedId(): void
    {
        $this->service->create($this->createCommand());

        $this->assertSame([StaffCreated::class], $this->staff->releasedClasses());

        $event = $this->staff->released[0];
        $this->assertInstanceOf(StaffCreated::class, $event);
        $this->assertSame(1, $event->staffId, 'The id must be backfilled before release.');
    }

    public function testCreateRunsInsideATransaction(): void
    {
        $this->service->create($this->createCommand());

        $this->assertSame(1, $this->transaction->started);
        $this->assertSame(1, $this->transaction->committed);
        $this->assertSame([true], $this->staff->activeDuringSave);
    }

    public function testAMissingBranchIsRejected(): void
    {
        $this->expectException(BranchNotFoundException::class);

        $this->service->create($this->createCommand(branchId: 999));
    }

    public function testAnInactiveBranchCannotTakeStaff(): void
    {
        $branch = $this->branch(self::BRANCH);
        $branch->deactivate();
        $this->branches->add($branch);

        $this->expectException(StaffValidationException::class);
        $this->expectExceptionMessage('not active and cannot have staff added');

        $this->service->create($this->createCommand());
    }

    public function testARejectedCreatePersistsNothing(): void
    {
        $branch = $this->branch(self::BRANCH);
        $branch->deactivate();
        $this->branches->add($branch);

        try {
            $this->service->create($this->createCommand());
        } catch (StaffValidationException) {
            // expected
        }

        $this->assertSame(0, $this->staff->saveCount);
        $this->assertSame(0, $this->transaction->started);
        $this->assertSame([], $this->staff->released);
    }

    public function testFieldValidationIsLeftToTheAggregate(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('must not be empty');

        $this->service->create($this->createCommand(name: '   '));
    }

    public function testANegativeDisplayOrderIsLeftToTheAggregate(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->service->create(new CreateStaff(
            branchId: BranchId::fromInt(self::BRANCH),
            fullName: 'Sara Ahmed',
            displayOrder: -1,
        ));
    }

    public function testTwoStaffMayShareAName(): void
    {
        // There is deliberately no uniqueness rule, unlike the service catalogue.
        $first  = $this->service->create($this->createCommand());
        $second = $this->service->create($this->createCommand());

        $this->assertNotSame($first->toInt(), $second->toInt());
        $this->assertSame(
            $this->staff->get($first)->fullName(),
            $this->staff->get($second)->fullName()
        );
    }

    // ---------------------------------------------------------------------
    // Update details
    // ---------------------------------------------------------------------

    public function testUpdateDetailsAppliesNameAndPhone(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->service->updateDetails(new UpdateStaffDetails($id, 'Sara Al-Otaibi', $this->phone()));

        $staff = $this->staff->get($id);

        $this->assertSame('Sara Al-Otaibi', $staff->fullName());
        $this->assertTrue($staff->hasPhone());
    }

    public function testUpdateDetailsCoalescesIntoOneUpdateEvent(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->staff->released = [];

        $this->service->updateDetails(new UpdateStaffDetails($id, 'Sara Al-Otaibi', $this->phone()));

        $this->assertSame([StaffUpdated::class], $this->staff->releasedClasses());
    }

    public function testUpdateDetailsCanClearThePhone(): void
    {
        $id = $this->service->create(new CreateStaff(
            branchId: BranchId::fromInt(self::BRANCH),
            fullName: 'Sara Ahmed',
            phone: $this->phone(),
        ));

        $this->service->updateDetails(new UpdateStaffDetails($id, 'Sara Ahmed', null));

        $this->assertFalse($this->staff->get($id)->hasPhone());
    }

    public function testUpdatingAnUnknownStaffMemberIsRejected(): void
    {
        $this->expectException(StaffNotFoundException::class);

        $this->service->updateDetails(new UpdateStaffDetails(StaffId::fromInt(404), 'X'));
    }

    public function testUpdateDetailsNeedsNoBranchLookup(): void
    {
        // Nothing about a detail edit depends on the branch, and the branch
        // cannot change — so a deactivated branch must not block a correction.
        $id     = $this->service->create($this->createCommand());
        $branch = $this->branch(self::BRANCH);
        $branch->deactivate();
        $this->branches->add($branch);

        $this->service->updateDetails(new UpdateStaffDetails($id, 'Sara Al-Otaibi'));

        $this->assertSame('Sara Al-Otaibi', $this->staff->get($id)->fullName());
    }

    // ---------------------------------------------------------------------
    // Activate / deactivate
    // ---------------------------------------------------------------------

    public function testDeactivateTakesThePersonOffTheRoster(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->staff->released = [];

        $this->service->deactivate(new DeactivateStaff($id));

        $this->assertFalse($this->staff->get($id)->isActive());
        $this->assertSame([StaffDeactivated::class], $this->staff->releasedClasses());
    }

    public function testActivateReturnsThePersonToTheRoster(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateStaff($id));
        $this->staff->released = [];

        $this->service->activate(new ActivateStaff($id));

        $this->assertTrue($this->staff->get($id)->isActive());
        $this->assertSame([StaffActivated::class], $this->staff->releasedClasses());
    }

    public function testAReactivationChecksNoUniquenessRule(): void
    {
        // Unlike ServiceCatalogService, nothing can have "taken the name" while
        // a person was off the roster, so a rehire always succeeds.
        $first = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateStaff($first));
        $this->service->create($this->createCommand());

        $this->service->activate(new ActivateStaff($first));

        $this->assertTrue($this->staff->get($first)->isActive());
    }

    public function testActivatingAnUnknownStaffMemberIsRejected(): void
    {
        $this->expectException(StaffNotFoundException::class);

        $this->service->activate(new ActivateStaff(StaffId::fromInt(404)));
    }

    public function testDeactivatingAnUnknownStaffMemberIsRejected(): void
    {
        $this->expectException(StaffNotFoundException::class);

        $this->service->deactivate(new DeactivateStaff(StaffId::fromInt(404)));
    }

    public function testAFormerStaffMemberCanStillBeCorrected(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateStaff($id));

        $this->service->updateDetails(new UpdateStaffDetails($id, 'Sara Al-Otaibi'));

        $this->assertSame('Sara Al-Otaibi', $this->staff->get($id)->fullName());
        $this->assertFalse($this->staff->get($id)->isActive());
    }

    // ---------------------------------------------------------------------
    // No unnecessary saves
    // ---------------------------------------------------------------------

    public function testAnUnchangedUpdateWritesNothing(): void
    {
        $id    = $this->service->create($this->createCommand());
        $saves = $this->staff->saveCount;

        $this->service->updateDetails(new UpdateStaffDetails($id, 'Sara Ahmed', null));

        $this->assertSame($saves, $this->staff->saveCount);
        $this->assertSame(1, $this->transaction->started, 'No transaction should open for a no-op.');
    }

    public function testRedundantActivationWritesNothing(): void
    {
        $id    = $this->service->create($this->createCommand());
        $saves = $this->staff->saveCount;

        $this->service->activate(new ActivateStaff($id));

        $this->assertSame($saves, $this->staff->saveCount);
    }

    public function testRedundantDeactivationWritesNothing(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateStaff($id));
        $saves = $this->staff->saveCount;

        $this->service->deactivate(new DeactivateStaff($id));

        $this->assertSame($saves, $this->staff->saveCount);
    }

    // ---------------------------------------------------------------------
    // Reorder
    // ---------------------------------------------------------------------

    public function testReorderAssignsPositionalDisplayOrder(): void
    {
        $a = $this->service->create($this->createCommand(name: 'A'));
        $b = $this->service->create($this->createCommand(name: 'B'));
        $c = $this->service->create($this->createCommand(name: 'C'));

        $this->service->reorder(new ReorderStaff(BranchId::fromInt(self::BRANCH), [$c, $a, $b]));

        $this->assertSame(0, $this->staff->get($c)->displayOrder());
        $this->assertSame(1, $this->staff->get($a)->displayOrder());
        $this->assertSame(2, $this->staff->get($b)->displayOrder());
    }

    public function testReorderWritesEveryChangedMemberInOneTransaction(): void
    {
        $a = $this->service->create($this->createCommand(name: 'A'));
        $b = $this->service->create($this->createCommand(name: 'B'));
        $this->transaction->started   = 0;
        $this->transaction->committed = 0;
        $this->staff->saveCount       = 0;

        $this->service->reorder(new ReorderStaff(BranchId::fromInt(self::BRANCH), [$b, $a]));

        $this->assertSame(1, $this->transaction->started, 'All reorder writes share one boundary.');
        $this->assertSame(1, $this->transaction->committed);
        $this->assertSame(1, $this->staff->saveCount, 'Only the member whose order moved is written.');
    }

    public function testReorderIsIdempotent(): void
    {
        $a = $this->service->create($this->createCommand(name: 'A'));
        $b = $this->service->create($this->createCommand(name: 'B'));
        $this->service->reorder(new ReorderStaff(BranchId::fromInt(self::BRANCH), [$a, $b]));

        $saves = $this->staff->saveCount;

        $this->service->reorder(new ReorderStaff(BranchId::fromInt(self::BRANCH), [$a, $b]));

        $this->assertSame($saves, $this->staff->saveCount, 'A reorder that changes nothing writes nothing.');
    }

    public function testAnEmptyReorderIsANoOp(): void
    {
        $this->service->reorder(new ReorderStaff(BranchId::fromInt(self::BRANCH), []));

        $this->assertSame(0, $this->staff->saveCount);
        $this->assertSame(0, $this->transaction->started);
    }

    public function testReorderRejectsAMemberFromAnotherBranch(): void
    {
        $this->branches->add($this->branch(self::OTHER_BRANCH));
        $mine   = $this->service->create($this->createCommand(name: 'A'));
        $theirs = $this->service->create($this->createCommand(branchId: self::OTHER_BRANCH, name: 'B'));

        $this->expectException(StaffValidationException::class);
        $this->expectExceptionMessage('do not belong to branch');

        $this->service->reorder(new ReorderStaff(BranchId::fromInt(self::BRANCH), [$mine, $theirs]));
    }

    public function testReorderRejectsAnUnknownId(): void
    {
        $a = $this->service->create($this->createCommand(name: 'A'));

        $this->expectException(StaffNotFoundException::class);

        $this->service->reorder(new ReorderStaff(
            BranchId::fromInt(self::BRANCH),
            [$a, StaffId::fromInt(404)]
        ));
    }

    public function testReorderRejectsDuplicateIds(): void
    {
        $a = $this->service->create($this->createCommand(name: 'A'));

        $this->expectException(StaffValidationException::class);
        $this->expectExceptionMessage('appeared more than once');

        $this->service->reorder(new ReorderStaff(BranchId::fromInt(self::BRANCH), [$a, $a]));
    }

    public function testARejectedReorderPersistsNothingAndMutatesNothing(): void
    {
        // Validation completes before any mutation, so a rejected reorder cannot
        // leave a half-changed aggregate behind.
        $this->branches->add($this->branch(self::OTHER_BRANCH));
        $mine   = $this->service->create($this->createCommand(name: 'A'));
        $theirs = $this->service->create($this->createCommand(branchId: self::OTHER_BRANCH, name: 'B'));

        $this->staff->saveCount     = 0;
        $this->transaction->started = 0;

        try {
            $this->service->reorder(new ReorderStaff(BranchId::fromInt(self::BRANCH), [$theirs, $mine]));
        } catch (StaffValidationException) {
            // expected
        }

        $this->assertSame(0, $this->staff->saveCount);
        $this->assertSame(0, $this->transaction->started);
        $this->assertSame(0, $this->staff->get($mine)->displayOrder(), 'Nothing may be mutated before validation.');
    }

    public function testReorderIncludesFormerStaff(): void
    {
        // Display order still matters for the admin list, which shows both.
        $a = $this->service->create($this->createCommand(name: 'A'));
        $b = $this->service->create($this->createCommand(name: 'B'));
        $this->service->deactivate(new DeactivateStaff($b));

        $this->service->reorder(new ReorderStaff(BranchId::fromInt(self::BRANCH), [$b, $a]));

        $this->assertSame(0, $this->staff->get($b)->displayOrder());
        $this->assertSame(1, $this->staff->get($a)->displayOrder());
    }

    // ---------------------------------------------------------------------
    // Transaction behaviour
    // ---------------------------------------------------------------------

    public function testAFailingWriteRollsBackAndPropagates(): void
    {
        $this->staff->failOnSave = new RuntimeException('database is on fire');

        try {
            $this->service->create($this->createCommand());
            self::fail('The repository failure must propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('database is on fire', $e->getMessage());
        }

        $this->assertSame(1, $this->transaction->started);
        $this->assertSame(0, $this->transaction->committed);
        $this->assertSame(1, $this->transaction->rolledBack);
        $this->assertFalse($this->transaction->active);
    }

    public function testNoEventsEscapeWhenTheWriteFails(): void
    {
        $this->staff->failOnSave = new RuntimeException('nope');

        try {
            $this->service->create($this->createCommand());
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame([], $this->staff->released);
    }

    public function testTheServiceItselfDispatchesNothing(): void
    {
        // No dispatcher is injected: every event reaches the outside world
        // through the repository, after the write (ADR-010).
        $this->service->create($this->createCommand());

        $this->assertCount(1, $this->staff->released);
        $this->assertSame([true], $this->staff->activeDuringSave);
    }

    // ---------------------------------------------------------------------
    // Reading
    //
    // The read API exists so the admin screens never hold a repository. What is
    // asserted is that it delegates and scopes; how rows are fetched belongs to
    // the repository's own integration suite.
    // ---------------------------------------------------------------------

    public function testTheRosterIsListedForTheBranchThatWasAsked(): void
    {
        $this->branches->add($this->branch(self::OTHER_BRANCH));

        $this->service->create($this->createCommand());
        $this->service->create($this->createCommand(self::OTHER_BRANCH, 'Omar Khan'));

        $listed = $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));

        $this->assertCount(1, $listed->items);
        $this->assertSame('Sara Ahmed', $listed->items[0]->fullName());
    }

    public function testFormerStaffAreListedToo(): void
    {
        // Hiding them would leave no route to bring someone back.
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateStaff($id));

        $listed = $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));

        $this->assertCount(1, $listed->items);
        $this->assertFalse($listed->items[0]->isActive());
    }

    public function testGetLoadsASingleStaffMember(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->assertSame('Sara Ahmed', $this->service->get($id)->fullName());
    }

    public function testGetRefusesAnIdentifierThatDoesNotExist(): void
    {
        $this->expectException(StaffNotFoundException::class);

        $this->service->get(StaffId::fromInt(404));
    }

    public function testReadingOpensNoTransaction(): void
    {
        // A read is not a write boundary; opening one would be a round trip
        // bought for nothing.
        $this->service->create($this->createCommand());

        $before = $this->transaction->started;

        $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));

        $this->assertSame($before, $this->transaction->started);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function phone(string $input = '+966500000123'): PhoneNumber
    {
        return PhoneNumber::fromInput($input);
    }

    private function createCommand(
        int $branchId = self::BRANCH,
        string $name = 'Sara Ahmed',
    ): CreateStaff {
        return new CreateStaff(
            branchId: BranchId::fromInt($branchId),
            fullName: $name,
        );
    }

    private function branch(int $id): Branch
    {
        $branch = Branch::create(
            slug: Slug::fromString('branch-' . $id),
            name: 'Branch ' . $id,
            timezone: Timezone::fromString('Asia/Riyadh'),
            currency: Currency::fromCode('SAR'),
        );
        $branch->assignId(BranchId::fromInt($id));

        return $branch;
    }
}
