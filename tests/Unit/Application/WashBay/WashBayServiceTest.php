<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\WashBay;

use AutoWashManager\Application\WashBay\Command\ActivateWashBay;
use AutoWashManager\Application\WashBay\Command\CreateWashBay;
use AutoWashManager\Application\WashBay\Command\DeactivateWashBay;
use AutoWashManager\Application\WashBay\Command\RenameWashBay;
use AutoWashManager\Application\WashBay\Command\ReorderWashBays;
use AutoWashManager\Application\WashBay\Exception\WashBayValidationException;
use AutoWashManager\Application\WashBay\WashBayService;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\Timezone;
use AutoWashManager\Domain\WashBay\Event\WashBayActivated;
use AutoWashManager\Domain\WashBay\Event\WashBayCreated;
use AutoWashManager\Domain\WashBay\Event\WashBayDeactivated;
use AutoWashManager\Domain\WashBay\Event\WashBayUpdated;
use AutoWashManager\Domain\WashBay\Exception\WashBayNotFoundException;
use AutoWashManager\Domain\WashBay\WashBayId;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeBranchRepository;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use AutoWashManager\Tests\Unit\Application\WashBay\Support\FakeWashBayRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The application service's own responsibilities: the branch rules, the
 * active-label uniqueness rule, ownership on reorder, and transaction
 * boundaries.
 *
 * Aggregate-internal rules are NOT re-tested here — they belong to the Domain
 * suite. What is asserted is that the service delegates to the aggregate and
 * neither duplicates nor bypasses it.
 *
 * @covers \AutoWashManager\Application\WashBay\WashBayService
 * @covers \AutoWashManager\Application\WashBay\Exception\WashBayValidationException
 */
final class WashBayServiceTest extends TestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;

    private WashBayService $service;
    private FakeWashBayRepository $washBays;
    private FakeBranchRepository $branches;
    private FakeTransaction $transaction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transaction = new FakeTransaction();
        $this->washBays    = new FakeWashBayRepository($this->transaction);
        $this->branches    = new FakeBranchRepository();

        $this->branches->add($this->branch(self::BRANCH));

        $this->service = new WashBayService(
            $this->washBays,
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

    public function testCreatePersistsAnActiveBay(): void
    {
        $id      = $this->service->create($this->createCommand());
        $washBay = $this->washBays->get($id);

        $this->assertSame('Bay 1', $washBay->name());
        $this->assertSame(self::BRANCH, $washBay->branchId()->toInt());
        $this->assertTrue($washBay->isActive());
    }

    public function testCreateCarriesTheDisplayOrder(): void
    {
        $id = $this->service->create(new CreateWashBay(
            branchId: BranchId::fromInt(self::BRANCH),
            name: 'Bay 1',
            displayOrder: 4,
        ));

        $this->assertSame(4, $this->washBays->get($id)->displayOrder());
    }

    public function testCreateReleasesTheCreatedEventWithTheAssignedId(): void
    {
        $this->service->create($this->createCommand());

        $this->assertSame([WashBayCreated::class], $this->washBays->releasedClasses());

        $event = $this->washBays->released[0];
        $this->assertInstanceOf(WashBayCreated::class, $event);
        $this->assertSame(1, $event->washBayId, 'The id must be backfilled before release.');
    }

    public function testCreateRunsInsideATransaction(): void
    {
        $this->service->create($this->createCommand());

        $this->assertSame(1, $this->transaction->started);
        $this->assertSame(1, $this->transaction->committed);
        $this->assertSame([true], $this->washBays->activeDuringSave);
    }

    public function testAMissingBranchIsRejected(): void
    {
        $this->expectException(BranchNotFoundException::class);

        $this->service->create($this->createCommand(branchId: 999));
    }

    public function testAnInactiveBranchCannotTakeWashBays(): void
    {
        $this->deactivateBranch(self::BRANCH);

        $this->expectException(WashBayValidationException::class);
        $this->expectExceptionMessage('not active and cannot have wash bays added');

        $this->service->create($this->createCommand());
    }

    public function testARejectedCreatePersistsNothing(): void
    {
        $this->deactivateBranch(self::BRANCH);

        try {
            $this->service->create($this->createCommand());
        } catch (WashBayValidationException) {
            // expected
        }

        $this->assertSame(0, $this->washBays->saveCount);
        $this->assertSame(0, $this->transaction->started);
        $this->assertSame([], $this->washBays->released);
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

        $this->service->create(new CreateWashBay(
            branchId: BranchId::fromInt(self::BRANCH),
            name: 'Bay 1',
            displayOrder: -1,
        ));
    }

    // ---------------------------------------------------------------------
    // Active-label uniqueness — the rule this service owns
    // ---------------------------------------------------------------------

    public function testASecondActiveBayCannotTakeTheSameLabel(): void
    {
        $this->service->create($this->createCommand());

        $this->expectException(WashBayValidationException::class);
        $this->expectExceptionMessage('already exists at branch');

        $this->service->create($this->createCommand());
    }

    public function testADuplicateLabelPersistsNothing(): void
    {
        $this->service->create($this->createCommand());
        $this->washBays->saveCount   = 0;
        $this->transaction->started  = 0;
        $this->washBays->released    = [];

        try {
            $this->service->create($this->createCommand());
        } catch (WashBayValidationException) {
            // expected
        }

        $this->assertSame(0, $this->washBays->saveCount);
        $this->assertSame(0, $this->transaction->started);
        $this->assertSame([], $this->washBays->released, 'A rejected create must dispatch nothing.');
    }

    public function testTheUniquenessCheckSeesTheNormalisedLabel(): void
    {
        // The label is normalised by the aggregate before the check runs, so
        // "  Bay   1  " collides with "Bay 1". This is why the aggregate is
        // constructed before the question is asked.
        $this->service->create($this->createCommand());

        $this->expectException(WashBayValidationException::class);

        $this->service->create($this->createCommand(name: '  Bay   1  '));
    }

    public function testAnotherBranchMayUseTheSameLabel(): void
    {
        $this->branches->add($this->branch(self::OTHER_BRANCH));

        $this->service->create($this->createCommand());
        $theirs = $this->service->create($this->createCommand(branchId: self::OTHER_BRANCH));

        $this->assertSame('Bay 1', $this->washBays->get($theirs)->name());
    }

    public function testADecommissionedBayDoesNotBlockTheLabel(): void
    {
        // The rule is about two ACTIVE bays: a rebuilt bay may take a retired
        // one's label, which is exactly why this is not a database UNIQUE.
        $old = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateWashBay($old));

        $new = $this->service->create($this->createCommand());

        $this->assertNotSame($old->toInt(), $new->toInt());
        $this->assertSame('Bay 1', $this->washBays->get($new)->name());
    }

    public function testTheServiceNeverComparesLabelsItself(): void
    {
        // Every uniqueness decision goes through the repository seam, so the
        // module has exactly one answer to "are these the same label".
        $this->washBays->nameChecks = 0;

        $this->service->create($this->createCommand());

        $this->assertSame(1, $this->washBays->nameChecks, 'Create asks the repository exactly once.');
    }

    // ---------------------------------------------------------------------
    // Rename
    // ---------------------------------------------------------------------

    public function testRenameAppliesTheNewLabel(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->service->rename(new RenameWashBay($id, 'Tunnel'));

        $this->assertSame('Tunnel', $this->washBays->get($id)->name());
    }

    public function testRenameReleasesAnUpdateEvent(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->washBays->released = [];

        $this->service->rename(new RenameWashBay($id, 'Tunnel'));

        $this->assertSame([WashBayUpdated::class], $this->washBays->releasedClasses());
    }

    public function testRenamingToAnotherActiveBaysLabelIsRejected(): void
    {
        $this->service->create($this->createCommand(name: 'Bay 1'));
        $second = $this->service->create($this->createCommand(name: 'Bay 2'));

        $this->expectException(WashBayValidationException::class);
        $this->expectExceptionMessage('already exists at branch');

        $this->service->rename(new RenameWashBay($second, 'Bay 1'));
    }

    public function testARejectedRenameIsNeverPersisted(): void
    {
        // Mutate-then-verify: the instance is changed in memory to obtain the
        // normalised label, then discarded unsaved when the check fails.
        $this->service->create($this->createCommand(name: 'Bay 1'));
        $second = $this->service->create($this->createCommand(name: 'Bay 2'));

        $this->washBays->saveCount  = 0;
        $this->transaction->started = 0;
        $this->washBays->released   = [];

        try {
            $this->service->rename(new RenameWashBay($second, 'Bay 1'));
        } catch (WashBayValidationException) {
            // expected
        }

        $this->assertSame(0, $this->washBays->saveCount);
        $this->assertSame(0, $this->transaction->started);
        $this->assertSame([], $this->washBays->released);
    }

    public function testRenamingToItsOwnLabelDoesNotCollideWithItself(): void
    {
        // The exclusion argument exists so a bay is never its own conflict.
        $id = $this->service->create($this->createCommand());

        $this->service->rename(new RenameWashBay($id, 'Bay 1'));

        $this->assertSame('Bay 1', $this->washBays->get($id)->name());
    }

    public function testADecommissionedBayMayTakeAnActiveLabel(): void
    {
        // The rule guards two ACTIVE bays, so a retired bay is free to be
        // relabelled without checking. Reactivation is where it is re-checked.
        $this->service->create($this->createCommand(name: 'Bay 1'));
        $retired = $this->service->create($this->createCommand(name: 'Bay 2'));
        $this->service->deactivate(new DeactivateWashBay($retired));

        $this->service->rename(new RenameWashBay($retired, 'Bay 1'));

        $this->assertSame('Bay 1', $this->washBays->get($retired)->name());
    }

    public function testRenamingAnUnknownBayIsRejected(): void
    {
        $this->expectException(WashBayNotFoundException::class);

        $this->service->rename(new RenameWashBay(WashBayId::fromInt(404), 'X'));
    }

    public function testRenameNeedsNoBranchLookup(): void
    {
        // Nothing about a relabel depends on the branch, and the branch cannot
        // change — so a deactivated branch must not block a correction.
        $id = $this->service->create($this->createCommand());
        $this->deactivateBranch(self::BRANCH);

        $this->service->rename(new RenameWashBay($id, 'Tunnel'));

        $this->assertSame('Tunnel', $this->washBays->get($id)->name());
    }

    public function testAnEmptyLabelOnRenameIsLeftToTheAggregate(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->expectException(InvalidValueException::class);

        $this->service->rename(new RenameWashBay($id, '   '));
    }

    // ---------------------------------------------------------------------
    // Activate / deactivate
    // ---------------------------------------------------------------------

    public function testDeactivateRemovesTheBayFromCapacity(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->washBays->released = [];

        $this->service->deactivate(new DeactivateWashBay($id));

        $this->assertFalse($this->washBays->get($id)->isActive());
        $this->assertSame([WashBayDeactivated::class], $this->washBays->releasedClasses());
    }

    public function testActivateReturnsTheBayToCapacity(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateWashBay($id));
        $this->washBays->released = [];

        $this->service->activate(new ActivateWashBay($id));

        $this->assertTrue($this->washBays->get($id)->isActive());
        $this->assertSame([WashBayActivated::class], $this->washBays->releasedClasses());
    }

    public function testReactivationIsRefusedWhenTheLabelHasBeenTaken(): void
    {
        // Unlike StaffService, a bay CAN be locked out on the way back in: a
        // replacement may have taken its label while it was out of service.
        $old = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateWashBay($old));
        $this->service->create($this->createCommand());

        $this->expectException(WashBayValidationException::class);
        $this->expectExceptionMessage('already exists at branch');

        $this->service->activate(new ActivateWashBay($old));
    }

    public function testARefusedReactivationLeavesTheBayInactive(): void
    {
        $old = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateWashBay($old));
        $this->service->create($this->createCommand());

        $this->washBays->saveCount = 0;

        try {
            $this->service->activate(new ActivateWashBay($old));
        } catch (WashBayValidationException) {
            // expected
        }

        $this->assertFalse($this->washBays->get($old)->isActive(), 'The check runs before the mutation.');
        $this->assertSame(0, $this->washBays->saveCount);
    }

    public function testReactivationSucceedsWhenTheLabelIsStillFree(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateWashBay($id));

        $this->service->activate(new ActivateWashBay($id));

        $this->assertTrue($this->washBays->get($id)->isActive());
    }

    public function testActivatingAnUnknownBayIsRejected(): void
    {
        $this->expectException(WashBayNotFoundException::class);

        $this->service->activate(new ActivateWashBay(WashBayId::fromInt(404)));
    }

    public function testDeactivatingAnUnknownBayIsRejected(): void
    {
        $this->expectException(WashBayNotFoundException::class);

        $this->service->deactivate(new DeactivateWashBay(WashBayId::fromInt(404)));
    }

    public function testADecommissionedBayCanStillBeCorrected(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateWashBay($id));

        $this->service->rename(new RenameWashBay($id, 'Old Bay 1'));

        $this->assertSame('Old Bay 1', $this->washBays->get($id)->name());
        $this->assertFalse($this->washBays->get($id)->isActive());
    }

    // ---------------------------------------------------------------------
    // No unnecessary saves
    // ---------------------------------------------------------------------

    public function testAnUnchangedRenameWritesNothing(): void
    {
        $id    = $this->service->create($this->createCommand());
        $saves = $this->washBays->saveCount;

        $this->service->rename(new RenameWashBay($id, 'Bay 1'));

        $this->assertSame($saves, $this->washBays->saveCount);
        $this->assertSame(1, $this->transaction->started, 'No transaction should open for a no-op.');
    }

    public function testRedundantActivationWritesNothing(): void
    {
        $id    = $this->service->create($this->createCommand());
        $saves = $this->washBays->saveCount;

        $this->service->activate(new ActivateWashBay($id));

        $this->assertSame($saves, $this->washBays->saveCount);
    }

    public function testRedundantActivationChecksNoUniquenessRule(): void
    {
        // An already-active bay cannot conflict with itself, so the question is
        // never asked — and an active bay can never be locked out of its own
        // label by a redundant call.
        $id = $this->service->create($this->createCommand());
        $this->washBays->nameChecks = 0;

        $this->service->activate(new ActivateWashBay($id));

        $this->assertSame(0, $this->washBays->nameChecks);
    }

    public function testRedundantDeactivationWritesNothing(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateWashBay($id));
        $saves = $this->washBays->saveCount;

        $this->service->deactivate(new DeactivateWashBay($id));

        $this->assertSame($saves, $this->washBays->saveCount);
    }

    // ---------------------------------------------------------------------
    // Reorder
    // ---------------------------------------------------------------------

    public function testReorderAssignsPositionalDisplayOrder(): void
    {
        $a = $this->service->create($this->createCommand(name: 'Bay 1'));
        $b = $this->service->create($this->createCommand(name: 'Bay 2'));
        $c = $this->service->create($this->createCommand(name: 'Bay 3'));

        $this->service->reorder(new ReorderWashBays(BranchId::fromInt(self::BRANCH), [$c, $a, $b]));

        $this->assertSame(0, $this->washBays->get($c)->displayOrder());
        $this->assertSame(1, $this->washBays->get($a)->displayOrder());
        $this->assertSame(2, $this->washBays->get($b)->displayOrder());
    }

    public function testReorderWritesEveryChangedBayInOneTransaction(): void
    {
        $a = $this->service->create($this->createCommand(name: 'Bay 1'));
        $b = $this->service->create($this->createCommand(name: 'Bay 2'));
        $this->transaction->started   = 0;
        $this->transaction->committed = 0;
        $this->washBays->saveCount    = 0;

        $this->service->reorder(new ReorderWashBays(BranchId::fromInt(self::BRANCH), [$b, $a]));

        $this->assertSame(1, $this->transaction->started, 'All reorder writes share one boundary.');
        $this->assertSame(1, $this->transaction->committed);
        $this->assertSame(1, $this->washBays->saveCount, 'Only the bay whose order moved is written.');
    }

    public function testReorderIsIdempotent(): void
    {
        $a = $this->service->create($this->createCommand(name: 'Bay 1'));
        $b = $this->service->create($this->createCommand(name: 'Bay 2'));
        $this->service->reorder(new ReorderWashBays(BranchId::fromInt(self::BRANCH), [$a, $b]));

        $saves = $this->washBays->saveCount;

        $this->service->reorder(new ReorderWashBays(BranchId::fromInt(self::BRANCH), [$a, $b]));

        $this->assertSame($saves, $this->washBays->saveCount, 'A reorder that changes nothing writes nothing.');
    }

    public function testAnEmptyReorderIsANoOp(): void
    {
        $this->service->reorder(new ReorderWashBays(BranchId::fromInt(self::BRANCH), []));

        $this->assertSame(0, $this->washBays->saveCount);
        $this->assertSame(0, $this->transaction->started);
    }

    public function testReorderChecksNoUniquenessRule(): void
    {
        // A reorder cannot touch a label, so it has no reason to ask.
        $a = $this->service->create($this->createCommand(name: 'Bay 1'));
        $b = $this->service->create($this->createCommand(name: 'Bay 2'));
        $this->washBays->nameChecks = 0;

        $this->service->reorder(new ReorderWashBays(BranchId::fromInt(self::BRANCH), [$b, $a]));

        $this->assertSame(0, $this->washBays->nameChecks);
    }

    public function testReorderRejectsABayFromAnotherBranch(): void
    {
        $this->branches->add($this->branch(self::OTHER_BRANCH));
        $mine   = $this->service->create($this->createCommand(name: 'Bay 1'));
        $theirs = $this->service->create($this->createCommand(branchId: self::OTHER_BRANCH, name: 'Bay 2'));

        $this->expectException(WashBayValidationException::class);
        $this->expectExceptionMessage('do not belong to branch');

        $this->service->reorder(new ReorderWashBays(BranchId::fromInt(self::BRANCH), [$mine, $theirs]));
    }

    public function testReorderRejectsAnUnknownId(): void
    {
        $a = $this->service->create($this->createCommand());

        $this->expectException(WashBayNotFoundException::class);

        $this->service->reorder(new ReorderWashBays(
            BranchId::fromInt(self::BRANCH),
            [$a, WashBayId::fromInt(404)]
        ));
    }

    public function testReorderRejectsDuplicateIds(): void
    {
        $a = $this->service->create($this->createCommand());

        $this->expectException(WashBayValidationException::class);
        $this->expectExceptionMessage('appeared more than once');

        $this->service->reorder(new ReorderWashBays(BranchId::fromInt(self::BRANCH), [$a, $a]));
    }

    public function testARejectedReorderPersistsNothingAndMutatesNothing(): void
    {
        // Validation completes before any mutation, so a rejected reorder cannot
        // leave a half-changed aggregate behind.
        $this->branches->add($this->branch(self::OTHER_BRANCH));
        $mine   = $this->service->create($this->createCommand(name: 'Bay 1'));
        $theirs = $this->service->create($this->createCommand(branchId: self::OTHER_BRANCH, name: 'Bay 2'));

        $this->washBays->saveCount  = 0;
        $this->transaction->started = 0;

        try {
            $this->service->reorder(new ReorderWashBays(BranchId::fromInt(self::BRANCH), [$theirs, $mine]));
        } catch (WashBayValidationException) {
            // expected
        }

        $this->assertSame(0, $this->washBays->saveCount);
        $this->assertSame(0, $this->transaction->started);
        $this->assertSame(
            0,
            $this->washBays->get($mine)->displayOrder(),
            'Nothing may be mutated before validation.'
        );
    }

    public function testReorderIncludesDecommissionedBays(): void
    {
        // Display order still matters for the admin list, which shows both.
        $a = $this->service->create($this->createCommand(name: 'Bay 1'));
        $b = $this->service->create($this->createCommand(name: 'Bay 2'));
        $this->service->deactivate(new DeactivateWashBay($b));

        $this->service->reorder(new ReorderWashBays(BranchId::fromInt(self::BRANCH), [$b, $a]));

        $this->assertSame(0, $this->washBays->get($b)->displayOrder());
        $this->assertSame(1, $this->washBays->get($a)->displayOrder());
    }

    // ---------------------------------------------------------------------
    // Transaction behaviour
    // ---------------------------------------------------------------------

    public function testAFailingWriteRollsBackAndPropagates(): void
    {
        $this->washBays->failOnSave = new RuntimeException('database is on fire');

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

    public function testAFailingRenameWriteRollsBack(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->washBays->failOnSave = new RuntimeException('write failed');

        try {
            $this->service->rename(new RenameWashBay($id, 'Tunnel'));
            self::fail('The repository failure must propagate.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(1, $this->transaction->rolledBack);
    }

    public function testAFailingReorderWriteRollsBackTheWholeBatch(): void
    {
        $a = $this->service->create($this->createCommand(name: 'Bay 1'));
        $b = $this->service->create($this->createCommand(name: 'Bay 2'));

        $this->transaction->committed = 0;
        $this->washBays->failOnSave   = new RuntimeException('write failed');

        try {
            $this->service->reorder(new ReorderWashBays(BranchId::fromInt(self::BRANCH), [$b, $a]));
            self::fail('The repository failure must propagate.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(1, $this->transaction->rolledBack, 'A partial reorder must never be committed.');
        $this->assertSame(0, $this->transaction->committed);
    }

    public function testNoEventsEscapeWhenTheWriteFails(): void
    {
        $this->washBays->failOnSave = new RuntimeException('nope');

        try {
            $this->service->create($this->createCommand());
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame([], $this->washBays->released);
    }

    public function testTheServiceItselfDispatchesNothing(): void
    {
        // No dispatcher is injected: every event reaches the outside world
        // through the repository, after the write (ADR-010).
        $this->service->create($this->createCommand());

        $this->assertCount(1, $this->washBays->released);
        $this->assertSame([true], $this->washBays->activeDuringSave);
    }

    // ---------------------------------------------------------------------
    // Scope guard — the approved architecture keeps scheduling out
    // ---------------------------------------------------------------------

    public function testTheServiceExposesNoSchedulingUseCases(): void
    {
        // Availability, occupancy and assignment belong to later modules. If one
        // of these appears here, the Application layer has started absorbing a
        // concern the approved architecture placed elsewhere.
        foreach (
            [
                'markUnderMaintenance', 'scheduleDowntime', 'occupy', 'release',
                'assignBooking', 'findAvailable', 'isAvailableAt',
            ] as $method
        ) {
            $this->assertFalse(
                method_exists(WashBayService::class, $method),
                sprintf('%s() belongs to a later module, not the WashBay application service.', $method)
            );
        }
    }

    // ---------------------------------------------------------------------
    // Reading
    //
    // The read API exists so the admin screens never hold a repository. What is
    // asserted is that it delegates and scopes; how rows are fetched belongs to
    // the repository's own integration suite.
    // ---------------------------------------------------------------------

    public function testBaysAreListedForTheBranchThatWasAsked(): void
    {
        $this->branches->add($this->branch(self::OTHER_BRANCH));

        $this->service->create($this->createCommand());
        $this->service->create($this->createCommand(self::OTHER_BRANCH, 'Bay A'));

        $listed = $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));

        $this->assertCount(1, $listed->items);
        $this->assertSame('Bay 1', $listed->items[0]->name());
    }

    public function testDecommissionedBaysAreListedToo(): void
    {
        // Hiding them would leave no route to return one to service.
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateWashBay($id));

        $listed = $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));

        $this->assertCount(1, $listed->items);
        $this->assertFalse($listed->items[0]->isActive());
    }

    public function testGetLoadsASingleBay(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->assertSame('Bay 1', $this->service->get($id)->name());
    }

    public function testGetRefusesAnIdentifierThatDoesNotExist(): void
    {
        $this->expectException(WashBayNotFoundException::class);

        $this->service->get(WashBayId::fromInt(404));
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

    private function createCommand(
        int $branchId = self::BRANCH,
        string $name = 'Bay 1',
    ): CreateWashBay {
        return new CreateWashBay(
            branchId: BranchId::fromInt($branchId),
            name: $name,
        );
    }

    private function deactivateBranch(int $id): void
    {
        $branch = $this->branch($id);
        $branch->deactivate();
        $this->branches->add($branch);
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
