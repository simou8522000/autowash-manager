<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\WashBay;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Persistence contract for wash bays. Follows the Service/Staff scoping rule
 * exactly.
 *
 * SCOPING:
 *   - find()/get() by WashBayId are UNSCOPED — the surrogate id is globally
 *     unique and cannot leak a list.
 *   - Every collection and business-key query is BRANCH-SCOPED.
 *
 * THERE IS NO delete() (ADR-018). A decommissioned bay is deactivated; the record
 * and the history pointing at it survive.
 *
 * NO UNIQUE NAME CONSTRAINT AT THE ENGINE LEVEL. activeNameExists() exists
 * because the rule is "no two ACTIVE bays at a branch share a label" — which a
 * database UNIQUE cannot express, since a decommissioned bay must be free to keep
 * its old label while a rebuilt one takes it. Same reasoning and same method
 * shape as ServiceRepositoryInterface::activeNameExists().
 *
 * DELIBERATELY MINIMAL. Two things a reader might expect are absent on purpose:
 *
 *   - No findManyByIds(). Service needs it to build booking snapshots; nothing
 *     assigns a booking to a bay yet, so adding it now would be speculative. It
 *     is an additive change when the assignment module arrives.
 *   - No availability query — findFreeAt(), findOccupied() and friends. Occupancy
 *     is derived from bookings over a time range, so those queries belong to the
 *     scheduling read model, which will span two tables. Putting one here would
 *     make this repository answer a question its own table cannot.
 */
interface WashBayRepositoryInterface
{
    /**
     * Inserts or updates, then dispatches the entity's recorded events (ADR-010).
     *
     * On insert the generated id is assigned back to the aggregate.
     */
    public function save(WashBay $washBay): void;

    /**
     * @throws Exception\WashBayNotFoundException
     */
    public function get(WashBayId $id): WashBay;

    public function find(WashBayId $id): ?WashBay;

    /**
     * Whether an ACTIVE bay already holds this label at the branch, optionally
     * ignoring one bay (so a rename can check without matching itself). The
     * application layer calls this to enforce the duplicate rule.
     */
    public function activeNameExists(BranchId $branchId, string $name, ?WashBayId $excluding = null): bool;

    /**
     * Every bay, including decommissioned ones — the admin list screen.
     *
     * @return PaginatedResult<WashBay>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult;

    /**
     * The branch's current capacity, in display order — the bays a scheduler may
     * place work in.
     *
     * @return PaginatedResult<WashBay>
     */
    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult;

    public function countAll(BranchId $branchId): int;

    /**
     * The branch's capacity as a number — how many cars it can hold at once.
     */
    public function countActive(BranchId $branchId): int;
}
