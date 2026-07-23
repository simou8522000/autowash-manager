<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Persistence contract for vehicles. Follows the Customer scoping rule exactly.
 *
 * SCOPING:
 *   - find()/get() by VehicleId are UNSCOPED — the surrogate id is globally
 *     unique and cannot leak a list.
 *   - Every collection and business-key query is BRANCH-SCOPED.
 *
 * There is no delete() (ADR-018). Removal is deactivation.
 *
 * findByPlate and activePlateExists consider ACTIVE vehicles only. This is the
 * mechanism behind the "no two active vehicles share a plate" rule and behind
 * plate re-use: a deactivated old record neither answers a plate lookup nor
 * blocks re-registering the plate on a new car.
 */
interface VehicleRepositoryInterface
{
    /**
     * Inserts or updates, then dispatches the entity's recorded events (ADR-010).
     *
     * @throws Exception\VehicleNotFoundException Never here; see get().
     */
    public function save(Vehicle $vehicle): void;

    /**
     * @throws Exception\VehicleNotFoundException
     */
    public function get(VehicleId $id): Vehicle;

    public function find(VehicleId $id): ?Vehicle;

    /**
     * The active vehicle currently registered to a plate at a branch, or null.
     *
     * Active-only and branch-scoped: this is the counter's "whose car is this?"
     * lookup.
     */
    public function findByPlate(BranchId $branchId, PlateNumber $plate): ?Vehicle;

    /**
     * Whether an ACTIVE vehicle already holds this plate at the branch,
     * optionally ignoring one vehicle (so a re-plate can check without matching
     * itself). The application layer calls this to enforce the duplicate rule.
     */
    public function activePlateExists(BranchId $branchId, PlateNumber $plate, ?VehicleId $excluding = null): bool;

    /**
     * A customer's vehicles. Branch-scoped in addition to the customer filter,
     * per the collection-scoping rule; the branch is the owning customer's.
     *
     * @return PaginatedResult<Vehicle>
     */
    public function findForCustomer(
        BranchId $branchId,
        CustomerId $customerId,
        Pagination $pagination,
    ): PaginatedResult;

    /**
     * @return PaginatedResult<Vehicle>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult;

    /**
     * @return PaginatedResult<Vehicle>
     */
    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult;

    /**
     * Free-text search over plate, make and model (not colour), within a branch.
     *
     * @return PaginatedResult<Vehicle>
     */
    public function search(BranchId $branchId, string $term, Pagination $pagination): PaginatedResult;

    public function countForCustomer(BranchId $branchId, CustomerId $customerId): int;

    public function countAll(BranchId $branchId): int;

    public function countActive(BranchId $branchId): int;
}
