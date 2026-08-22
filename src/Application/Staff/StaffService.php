<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Staff;

use AutoWashManager\Application\Staff\Command\ActivateStaff;
use AutoWashManager\Application\Staff\Command\CreateStaff;
use AutoWashManager\Application\Staff\Command\DeactivateStaff;
use AutoWashManager\Application\Staff\Command\ReorderStaff;
use AutoWashManager\Application\Staff\Command\UpdateStaffDetails;
use AutoWashManager\Application\Staff\Exception\StaffValidationException;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Staff\Exception\StaffNotFoundException;
use AutoWashManager\Domain\Staff\Staff;
use AutoWashManager\Domain\Staff\StaffId;
use AutoWashManager\Domain\Staff\StaffRepositoryInterface;

/**
 * Application service for the Staff roster.
 *
 * ORCHESTRATION ONLY. Every rule the aggregate can enforce with data it already
 * holds stays in the aggregate: name normalisation and emptiness, display-order
 * bounds, the null-safe phone comparison, idempotent activation. This service
 * adds exactly the rules that need something the aggregate cannot see.
 *
 * 1. THE BRANCH. A staff record references its branch by id and can never load
 *    it, so this service checks the branch exists and is active before anyone is
 *    added to its roster.
 *
 * 2. ROSTER OWNERSHIP ON REORDER. A reorder must not be able to reach another
 *    branch's roster, and no member may be listed twice.
 *
 * 3. TRANSACTION BOUNDARIES. Every write runs inside transactional(), so recorded
 *    events are buffered by the deferring dispatcher and released only after the
 *    commit (ADR-010). The service never dispatches an event itself.
 *
 * NOTABLY ABSENT COMPARED WITH ServiceCatalogService: there is no name-uniqueness
 * check anywhere, including on reactivation. Staff names are deliberately not
 * unique — two people called John Smith is ordinary — so there is no rule to
 * enforce and no query to support it.
 *
 * NO CLOCK IS INJECTED. No rule here depends on the current time, so the
 * aggregate stamps its own timestamps — the VehicleService pattern.
 *
 * Depends only on Domain contracts and a Core transaction contract; never on
 * Infrastructure or Database.
 */
final class StaffService
{
    public function __construct(
        private readonly StaffRepositoryInterface $staff,
        private readonly BranchRepositoryInterface $branches,
        private readonly TransactionInterface $transactions,
    ) {
    }

    /**
     * Adds a person to a branch's roster.
     *
     * @throws BranchNotFoundException   When the branch does not exist.
     * @throws StaffValidationException  When the branch is not active.
     * @throws InvalidValueException     When the aggregate rejects a field.
     */
    public function create(CreateStaff $command): StaffId
    {
        $this->assertBranchAcceptsStaff($command->branchId);

        $staff = Staff::create(
            branchId: $command->branchId,
            fullName: $command->fullName,
            phone: $command->phone,
            displayOrder: $command->displayOrder,
            role: $command->role,
            commissionPct: $command->commissionPct,
        );

        $this->transactions->transactional(function () use ($staff): void {
            $this->staff->save($staff);
        });

        return $staff->requireId();
    }

    /**
     * Corrects a staff member's name and contact number.
     *
     * No branch lookup is needed: nothing about a detail edit depends on the
     * branch, and the branch cannot change.
     *
     * @throws StaffNotFoundException
     * @throws InvalidValueException When the aggregate rejects a field.
     */
    public function updateDetails(UpdateStaffDetails $command): void
    {
        $staff = $this->staff->get($command->staffId);

        $staff->rename($command->fullName);
        $staff->changePhone($command->phone);

        $this->persistIfChanged($staff);
    }

    /**
     * Returns a former staff member to the roster.
     *
     * @throws StaffNotFoundException
     */
    public function activate(ActivateStaff $command): void
    {
        $staff = $this->staff->get($command->staffId);
        $staff->activate();

        $this->persistIfChanged($staff);
    }

    /**
     * @throws StaffNotFoundException
     */
    public function deactivate(DeactivateStaff $command): void
    {
        $staff = $this->staff->get($command->staffId);
        $staff->deactivate();

        $this->persistIfChanged($staff);
    }

    /**
     * Sets the roster's display order for a branch.
     *
     * Positional: the member at index 0 becomes display order 0. Every id is
     * loaded and proven to belong to the branch BEFORE anything is mutated, so a
     * rejected reorder never leaves a half-changed aggregate behind. All writes
     * then share one transaction, so a partial reorder cannot be committed.
     *
     * Members are resolved one at a time through get(). The roster is a handful
     * of rows and reordering is a rare administrative action, so the per-id
     * lookup is not worth widening the repository contract for; if it ever
     * becomes hot, a batched findManyByIds() is a purely additive change.
     *
     * @throws StaffNotFoundException    When an id does not exist at all.
     * @throws StaffValidationException  When an id is duplicated or belongs to
     *                                   another branch.
     */
    public function reorder(ReorderStaff $command): void
    {
        if ($command->orderedIds === []) {
            return;
        }

        $this->assertNoDuplicateIds($command->orderedIds);

        $roster = $this->loadRosterFor($command->branchId, $command->orderedIds);

        $changed = [];

        foreach ($command->orderedIds as $position => $id) {
            $member = $roster[$id->toInt()];
            $member->changeDisplayOrder($position);

            if ($member->hasRecordedEvents()) {
                $changed[] = $member;
            }
        }

        if ($changed === []) {
            return;
        }

        $this->transactions->transactional(function () use ($changed): void {
            foreach ($changed as $member) {
                $this->staff->save($member);
            }
        });
    }

    // -----------------------------------------------------------------------
    // Reading
    //
    // Thin, and deliberately present. The admin screens need to list and load
    // staff, and a controller holding a repository in order to read would also
    // be able to write with it. One collaborator, one direction — the same
    // reasoning, and the same two methods, as BranchService and
    // ServiceCatalogService.
    // -----------------------------------------------------------------------

    /**
     * The full roster for a branch, former staff included.
     *
     * Former staff are shown because hiding them would leave no route to bring
     * someone back.
     *
     * @return PaginatedResult<Staff>
     */
    public function list(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        return $this->staff->findAll($branchId, $pagination);
    }

    /**
     * @throws StaffNotFoundException
     */
    public function get(StaffId $id): Staff
    {
        return $this->staff->get($id);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Saves inside a transaction, but only when the aggregate actually changed.
     *
     * Every mutator on Staff is a no-op when given its current value, recording
     * no event and leaving updatedAt alone. Writing in that case would burn a
     * round trip to store a byte-identical row, so the absence of a recorded
     * event is taken as proof there is nothing to persist. Same approach as
     * ServiceCatalogService.
     */
    private function persistIfChanged(Staff $staff): void
    {
        if (!$staff->hasRecordedEvents()) {
            return;
        }

        $this->transactions->transactional(function () use ($staff): void {
            $this->staff->save($staff);
        });
    }

    /**
     * @throws BranchNotFoundException
     * @throws StaffValidationException
     */
    private function assertBranchAcceptsStaff(BranchId $branchId): void
    {
        if (!$this->branches->get($branchId)->isActive()) {
            throw StaffValidationException::branchInactive($branchId);
        }
    }

    /**
     * Loads every requested member and proves they all belong to the branch.
     *
     * Validation completes before any mutation, and every offending id is
     * collected so the caller sees the whole problem rather than the first one.
     *
     * @param list<StaffId> $ids
     *
     * @return array<int, Staff>
     *
     * @throws StaffNotFoundException
     * @throws StaffValidationException
     */
    private function loadRosterFor(BranchId $branchId, array $ids): array
    {
        $roster  = [];
        $foreign = [];

        foreach ($ids as $id) {
            $member = $this->staff->get($id);

            if (!$member->branchId()->equals($branchId)) {
                $foreign[] = $id->toInt();

                continue;
            }

            $roster[$id->toInt()] = $member;
        }

        if ($foreign !== []) {
            throw StaffValidationException::staffNotAtBranch($branchId, $foreign);
        }

        return $roster;
    }

    /**
     * @param list<StaffId> $ids
     *
     * @throws StaffValidationException
     */
    private function assertNoDuplicateIds(array $ids): void
    {
        $seen       = [];
        $duplicates = [];

        foreach ($ids as $id) {
            $value = $id->toInt();

            if (isset($seen[$value])) {
                $duplicates[$value] = true;
            }

            $seen[$value] = true;
        }

        if ($duplicates !== []) {
            throw StaffValidationException::duplicateStaffIds(array_keys($duplicates));
        }
    }
}
