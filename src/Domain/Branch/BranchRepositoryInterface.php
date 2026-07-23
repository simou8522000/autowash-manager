<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch;

use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PaginatedResult;

/**
 * Persistence contract for branches.
 *
 * Declared in the Domain and implemented in Infrastructure — the inversion that
 * lets the Application layer be tested with no database (ARCHITECTURE.md §7).
 *
 * THERE IS NO delete(). Deliberately, and permanently. A branch accumulates
 * bookings, customers, vehicles and payments; removing the row would either
 * orphan them or cascade into destroying revenue history an operator may be
 * legally required to keep. `deactivate()` on the entity expresses everything a
 * user means by "remove this location" while the record survives.
 *
 * Omitting the method rather than throwing from it is the point: a capability
 * that does not exist cannot be called by mistake, and no reviewer has to
 * notice.
 *
 * Note that save() covers both insert and update. The repository decides which
 * by asking whether the entity carries an identifier, so callers never choose
 * — and can never choose wrongly.
 */
interface BranchRepositoryInterface
{
    /**
     * Inserts or updates, then dispatches the entity's recorded events.
     *
     * On insert the generated identifier is assigned back to the entity.
     * Events are released only after the write succeeds, upholding ADR-010.
     *
     * @throws Exception\BranchPersistenceException On a database failure or slug collision.
     */
    public function save(Branch $branch): void;

    /**
     * @throws Exception\BranchNotFoundException
     */
    public function get(BranchId $id): Branch;

    public function find(BranchId $id): ?Branch;

    public function findBySlug(Slug $slug): ?Branch;

    /**
     * The branch marked as default, which every single-location install has.
     *
     * Null only on an installation whose seed has not yet run.
     */
    public function findDefault(): ?Branch;

    /**
     * @return PaginatedResult<Branch>
     */
    public function findAll(Pagination $pagination): PaginatedResult;

    /**
     * Active branches only — the set a booking form may offer.
     *
     * @return PaginatedResult<Branch>
     */
    public function findActive(Pagination $pagination): PaginatedResult;

    /**
     * Whether a slug is already taken, optionally ignoring one branch.
     *
     * The exclusion exists so an update can check without matching itself.
     */
    public function slugExists(Slug $slug, ?BranchId $excluding = null): bool;

    public function countAll(): int;

    public function countActive(): int;
}
