<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\ServiceCatalog;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Persistence contract for catalogue services. Follows the Customer/Vehicle
 * scoping rule exactly.
 *
 * SCOPING:
 *   - find()/get() by ServiceId are UNSCOPED — the surrogate id is globally
 *     unique and cannot leak a list.
 *   - Every collection and business-key query is BRANCH-SCOPED.
 *
 * THERE IS NO delete() (ADR-018). A service accrues booking lines that reference
 * its id; removing it would strand them. Retirement is deactivate().
 *
 * NO UNIQUE NAME CONSTRAINT AT THE ENGINE LEVEL. `activeNameExists()` exists
 * because the rule is "no two ACTIVE services at a branch share a name" — which
 * a database UNIQUE cannot express, since a retired service must be free to keep
 * its old name while a new one takes it. This is the same reasoning, and the same
 * method shape, as VehicleRepositoryInterface::activePlateExists().
 */
interface ServiceRepositoryInterface
{
    /**
     * Inserts or updates, then dispatches the entity's recorded events (ADR-010).
     *
     * On insert the generated id is assigned back to the aggregate.
     */
    public function save(Service $service): void;

    /**
     * @throws Exception\ServiceNotFoundException
     */
    public function get(ServiceId $id): Service;

    public function find(ServiceId $id): ?Service;

    /**
     * Loads several services at once, for building a booking's line snapshots.
     *
     * A multi-line booking needs every chosen service resolved before it can be
     * priced, and doing that one id at a time would put an N+1 on the single
     * hottest write path in the product. Branch-scoped, so an id belonging to
     * another branch simply does not come back — the caller compares what it
     * asked for against what it received.
     *
     * Order is not guaranteed; the caller keys the result by id.
     *
     * @param list<ServiceId> $ids
     *
     * @return list<Service>
     */
    public function findManyByIds(BranchId $branchId, array $ids): array;

    /**
     * Whether an ACTIVE service already holds this name at the branch,
     * optionally ignoring one service (so a rename can check without matching
     * itself). The application layer calls this to enforce the duplicate rule.
     */
    public function activeNameExists(BranchId $branchId, string $name, ?ServiceId $excluding = null): bool;

    /**
     * The full catalogue, including retired services — the admin list screen.
     *
     * @return PaginatedResult<Service>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult;

    /**
     * The bookable catalogue, in display order — what a booking form offers.
     *
     * @return PaginatedResult<Service>
     */
    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult;

    public function countAll(BranchId $branchId): int;

    public function countActive(BranchId $branchId): int;
}
