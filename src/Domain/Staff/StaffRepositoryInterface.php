<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Staff;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Persistence contract for staff. Follows the Vehicle/Service scoping rule
 * exactly.
 *
 * SCOPING:
 *   - find()/get() by StaffId are UNSCOPED — the surrogate id is globally unique
 *     and cannot leak a list.
 *   - Every collection query is BRANCH-SCOPED.
 *
 * THERE IS NO delete() (ADR-018). A leaver is deactivated; the record and its
 * history survive.
 *
 * DELIBERATELY MINIMAL. Every method below has a named caller in the roster
 * screens this module will grow. Three things a reader might expect are absent
 * on purpose:
 *
 *   - No activeNameExists(). Unlike Service, staff names are not unique — two
 *     people called John Smith is ordinary — so there is no rule for a query to
 *     support.
 *   - No findManyByIds(). Service needs it to build booking snapshots; nothing
 *     assigns staff to bookings yet, so adding it now would be speculative. It is
 *     an additive change when that module arrives.
 *   - No search(). A branch roster is a handful of rows; scanning costs less than
 *     the index would, and findAll() already serves the screen.
 */
interface StaffRepositoryInterface
{
    /**
     * Inserts or updates, then dispatches the entity's recorded events (ADR-010).
     *
     * On insert the generated id is assigned back to the aggregate.
     */
    public function save(Staff $staff): void;

    /**
     * @throws Exception\StaffNotFoundException
     */
    public function get(StaffId $id): Staff;

    public function find(StaffId $id): ?Staff;

    /**
     * The full roster, including former staff — the admin list screen.
     *
     * @return PaginatedResult<Staff>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult;

    /**
     * The current roster, in display order — who is available to be picked.
     *
     * @return PaginatedResult<Staff>
     */
    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult;

    public function countAll(BranchId $branchId): int;

    public function countActive(BranchId $branchId): int;
}
