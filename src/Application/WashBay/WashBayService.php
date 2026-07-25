<?php

declare(strict_types=1);

namespace AutoWashManager\Application\WashBay;

use AutoWashManager\Application\WashBay\Command\ActivateWashBay;
use AutoWashManager\Application\WashBay\Command\CreateWashBay;
use AutoWashManager\Application\WashBay\Command\DeactivateWashBay;
use AutoWashManager\Application\WashBay\Command\RenameWashBay;
use AutoWashManager\Application\WashBay\Command\ReorderWashBays;
use AutoWashManager\Application\WashBay\Exception\WashBayValidationException;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\WashBay\Exception\WashBayNotFoundException;
use AutoWashManager\Domain\WashBay\WashBay;
use AutoWashManager\Domain\WashBay\WashBayId;
use AutoWashManager\Domain\WashBay\WashBayRepositoryInterface;

/**
 * Application service for a branch's wash bays.
 *
 * ORCHESTRATION ONLY. Every rule the aggregate can enforce with data it already
 * holds stays in the aggregate: label normalisation and emptiness, display-order
 * bounds, idempotent activation. This service adds exactly the rules that need
 * something the aggregate cannot see.
 *
 * 1. THE BRANCH. A bay references its branch by id and can never load it, so this
 *    service checks the branch exists and is active before a bay is added to it.
 *
 * 2. LABEL UNIQUENESS ACROSS BAYS. "No two ACTIVE bays at a branch share a label"
 *    spans rows, so it lives here — deliberately not a database UNIQUE, which
 *    could not express the active-only qualifier and would block the legitimate
 *    decommission-and-rebuild cycle. Enforced through the same
 *    activeNameExists() seam ServiceCatalogService uses, with the comparison
 *    itself owned by the repository; this service never compares labels.
 *
 * 3. OWNERSHIP ON REORDER. A reorder must not be able to reach another branch's
 *    bays, and no bay may be listed twice.
 *
 * 4. TRANSACTION BOUNDARIES. Every write runs inside transactional(), so recorded
 *    events are buffered by the deferring dispatcher and released only after the
 *    commit (ADR-010). The service never dispatches an event itself.
 *
 * NO CLOCK IS INJECTED. No rule here depends on the current time, so the
 * aggregate stamps its own timestamps — the VehicleService pattern.
 *
 * WHY MUTATE-THEN-VERIFY. The uniqueness check needs the NORMALISED label, and
 * normalisation is the aggregate's business. So the change is applied to the
 * in-memory aggregate first and the check runs against the result. When the check
 * fails the exception is thrown before any write, and the mutated instance is
 * discarded unsaved — nothing is persisted and nothing is dispatched. Identical
 * reasoning to ServiceCatalogService.
 *
 * DELIBERATELY ABSENT: anything about when a bay is usable or what is in it.
 * Availability windows, occupancy and assignment belong to later modules, and
 * this service holds no hook, flag or placeholder for them.
 *
 * Depends only on Domain contracts and a Core transaction contract; never on
 * Infrastructure or Database.
 */
final class WashBayService
{
    public function __construct(
        private readonly WashBayRepositoryInterface $washBays,
        private readonly BranchRepositoryInterface $branches,
        private readonly TransactionInterface $transactions,
    ) {
    }

    /**
     * Adds a bay to a branch.
     *
     * @throws BranchNotFoundException    When the branch does not exist.
     * @throws WashBayValidationException When the branch is inactive or the label
     *                                    is already taken by an active bay.
     * @throws InvalidValueException      When the aggregate rejects a field.
     */
    public function create(CreateWashBay $command): WashBayId
    {
        $this->assertBranchAcceptsWashBays($command->branchId);

        // Constructed first so the label is normalised by the aggregate; the
        // uniqueness check then runs against the value that would be stored.
        $washBay = WashBay::create(
            branchId: $command->branchId,
            name: $command->name,
            displayOrder: $command->displayOrder,
        );

        $this->assertNameIsFree($command->branchId, $washBay->name());

        $this->transactions->transactional(function () use ($washBay): void {
            $this->washBays->save($washBay);
        });

        return $washBay->requireId();
    }

    /**
     * Relabels a bay.
     *
     * No branch lookup is needed: nothing about a relabel depends on the branch,
     * and the branch cannot change. A decommissioned branch must not block the
     * correction of a typo.
     *
     * The uniqueness re-check applies only while the bay is ACTIVE: a
     * decommissioned bay sharing a label with an active one is not a conflict,
     * because the rule is about two active bays.
     *
     * @throws WashBayNotFoundException
     * @throws WashBayValidationException When the new label is taken.
     * @throws InvalidValueException      When the aggregate rejects the label.
     */
    public function rename(RenameWashBay $command): void
    {
        $washBay = $this->washBays->get($command->washBayId);

        $washBay->rename($command->name);

        if ($washBay->isActive()) {
            $this->assertNameIsFree($washBay->branchId(), $washBay->name(), $command->washBayId);
        }

        $this->persistIfChanged($washBay);
    }

    /**
     * Returns a bay to the branch's capacity.
     *
     * The label rule is re-checked because another bay may have taken the label
     * while this one was out of service — the direct analogue of
     * ServiceCatalogService::activate().
     *
     * @throws WashBayNotFoundException
     * @throws WashBayValidationException When the label has since been taken.
     */
    public function activate(ActivateWashBay $command): void
    {
        $washBay = $this->washBays->get($command->washBayId);

        if (!$washBay->isActive()) {
            $this->assertNameIsFree($washBay->branchId(), $washBay->name(), $command->washBayId);
        }

        $washBay->activate();

        $this->persistIfChanged($washBay);
    }

    /**
     * Takes a bay out of the branch's capacity.
     *
     * @throws WashBayNotFoundException
     */
    public function deactivate(DeactivateWashBay $command): void
    {
        $washBay = $this->washBays->get($command->washBayId);
        $washBay->deactivate();

        $this->persistIfChanged($washBay);
    }

    /**
     * Sets the display order of a branch's bays.
     *
     * Positional: the bay at index 0 becomes display order 0. Every id is loaded
     * and proven to belong to the branch BEFORE anything is mutated, so a rejected
     * reorder never leaves a half-changed aggregate behind. All writes then share
     * one transaction, so a partial reorder cannot be committed.
     *
     * Bays are resolved one at a time through get(). A branch has a handful of
     * them and reordering is a rare administrative action, so the per-id lookup is
     * not worth widening the repository contract for — the same call
     * StaffService::reorder() makes, and for the same reason.
     *
     * No uniqueness check is involved: a reorder cannot touch a label.
     *
     * @throws WashBayNotFoundException   When an id does not exist at all.
     * @throws WashBayValidationException When an id is duplicated or belongs to
     *                                    another branch.
     */
    public function reorder(ReorderWashBays $command): void
    {
        if ($command->orderedIds === []) {
            return;
        }

        $this->assertNoDuplicateIds($command->orderedIds);

        $bays = $this->loadBaysFor($command->branchId, $command->orderedIds);

        $changed = [];

        foreach ($command->orderedIds as $position => $id) {
            $washBay = $bays[$id->toInt()];
            $washBay->changeDisplayOrder($position);

            if ($washBay->hasRecordedEvents()) {
                $changed[] = $washBay;
            }
        }

        if ($changed === []) {
            return;
        }

        $this->transactions->transactional(function () use ($changed): void {
            foreach ($changed as $washBay) {
                $this->washBays->save($washBay);
            }
        });
    }

    // -----------------------------------------------------------------------
    // Reading
    //
    // Thin, and deliberately present. The admin screens need to list and load
    // bays, and a controller holding a repository in order to read would also be
    // able to write with it. One collaborator, one direction — the same
    // reasoning, and the same two methods, as BranchService,
    // ServiceCatalogService and StaffService.
    //
    // findActive() is deliberately NOT surfaced. It answers "what is the
    // branch's capacity right now", which is a scheduling question no screen in
    // this module asks; exposing it here would be an API without a caller.
    // -----------------------------------------------------------------------

    /**
     * Every bay at a branch, decommissioned ones included.
     *
     * Decommissioned bays are shown because hiding them would leave no route to
     * return one to service.
     *
     * @return PaginatedResult<WashBay>
     */
    public function list(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        return $this->washBays->findAll($branchId, $pagination);
    }

    /**
     * @throws WashBayNotFoundException
     */
    public function get(WashBayId $id): WashBay
    {
        return $this->washBays->get($id);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Saves inside a transaction, but only when the aggregate actually changed.
     *
     * Every mutator on WashBay is a no-op when given its current value, recording
     * no event and leaving updatedAt alone. Writing in that case would burn a
     * round trip to store a byte-identical row, so the absence of a recorded event
     * is taken as proof there is nothing to persist. Same approach as
     * ServiceCatalogService and StaffService.
     */
    private function persistIfChanged(WashBay $washBay): void
    {
        if (!$washBay->hasRecordedEvents()) {
            return;
        }

        $this->transactions->transactional(function () use ($washBay): void {
            $this->washBays->save($washBay);
        });
    }

    /**
     * @throws BranchNotFoundException
     * @throws WashBayValidationException
     */
    private function assertBranchAcceptsWashBays(BranchId $branchId): void
    {
        if (!$this->branches->get($branchId)->isActive()) {
            throw WashBayValidationException::branchInactive($branchId);
        }
    }

    /**
     * The single place this module asks the uniqueness question.
     *
     * The comparison itself belongs to the repository, exactly as it does for
     * Service: how two labels are judged equal is a storage concern (collation),
     * and duplicating that judgement here would give the module two answers that
     * could disagree.
     *
     * @throws WashBayValidationException
     */
    private function assertNameIsFree(BranchId $branchId, string $name, ?WashBayId $excluding = null): void
    {
        if ($this->washBays->activeNameExists($branchId, $name, $excluding)) {
            throw WashBayValidationException::duplicateActiveName($branchId, $name);
        }
    }

    /**
     * Loads every requested bay and proves they all belong to the branch.
     *
     * Validation completes before any mutation, and every offending id is
     * collected so the caller sees the whole problem rather than the first one.
     *
     * @param list<WashBayId> $ids
     *
     * @return array<int, WashBay>
     *
     * @throws WashBayNotFoundException
     * @throws WashBayValidationException
     */
    private function loadBaysFor(BranchId $branchId, array $ids): array
    {
        $bays    = [];
        $foreign = [];

        foreach ($ids as $id) {
            $washBay = $this->washBays->get($id);

            if (!$washBay->branchId()->equals($branchId)) {
                $foreign[] = $id->toInt();

                continue;
            }

            $bays[$id->toInt()] = $washBay;
        }

        if ($foreign !== []) {
            throw WashBayValidationException::washBaysNotAtBranch($branchId, $foreign);
        }

        return $bays;
    }

    /**
     * @param list<WashBayId> $ids
     *
     * @throws WashBayValidationException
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
            throw WashBayValidationException::duplicateWashBayIds(array_keys($duplicates));
        }
    }
}
