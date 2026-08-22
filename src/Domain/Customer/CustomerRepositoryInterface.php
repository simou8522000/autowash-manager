<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Customer;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PhoneNumber;

/**
 * Persistence contract for customers. The reference for every branch-scoped
 * repository that follows.
 *
 * THE SCOPING RULE, MADE EXPLICIT IN THE METHOD SHAPES.
 *
 * A customer belongs to exactly one branch, and the phone number is only unique
 * WITHIN a branch, so every query that could return more than one row — or that
 * resolves a customer by the per-branch business key — takes a BranchId and is
 * scoped to it. That is what stops one branch's customer list from leaking
 * another branch's clients.
 *
 * The exceptions are the two surrogate-key lookups, `find()` and `get()`. The
 * CustomerId is globally unique, so a lookup by it returns exactly the one
 * intended row and cannot leak a list. Authorising that the caller is allowed to
 * see that particular customer's branch is an application-layer concern, checked
 * against the loaded entity's branchId — not something a repository can decide.
 *
 * THERE IS NO delete() (ADR-018). Removal is `deactivate()` on the entity;
 * legal erasure is a separate future service. The method is absent so it cannot
 * be called by mistake.
 *
 * save() covers insert and update; the repository chooses based on whether the
 * entity carries an id, so a caller never chooses wrongly.
 */
interface CustomerRepositoryInterface
{
    /**
     * Inserts or updates, then dispatches the entity's recorded events.
     *
     * On insert the generated id is assigned back to the entity, and its
     * per-branch phone uniqueness is enforced. Events are released only after
     * the write succeeds (ADR-010).
     *
     * @throws Exception\CustomerPersistenceException On a duplicate phone or database failure.
     */
    public function save(Customer $customer): void;

    /**
     * Surrogate-key lookup. Not branch-scoped — the id is globally unique.
     *
     * @throws Exception\CustomerNotFoundException
     */
    public function get(CustomerId $id): Customer;

    /**
     * Surrogate-key lookup. Not branch-scoped — the id is globally unique.
     */
    public function find(CustomerId $id): ?Customer;

    /**
     * Resolves a customer by their business identity within a branch.
     *
     * Branch-scoped because the phone is unique per branch, not globally. This
     * is the counter's primary lookup: "who is 0501234567 at this location?"
     */
    public function findByPhone(BranchId $branchId, PhoneNumber $phone): ?Customer;

    /**
     * @return PaginatedResult<Customer>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult;

    /**
     * Active customers only — the roster a booking flow may offer.
     *
     * @return PaginatedResult<Customer>
     */
    public function findActive(BranchId $branchId, Pagination $pagination): PaginatedResult;

    /**
     * Free-text search over name and phone, within a branch.
     *
     * @return PaginatedResult<Customer>
     */
    public function search(BranchId $branchId, string $term, Pagination $pagination): PaginatedResult;

    /**
     * Whether a phone is already registered in the branch, optionally ignoring
     * one customer (so an update can check without matching itself).
     */
    public function phoneExists(BranchId $branchId, PhoneNumber $phone, ?CustomerId $excluding = null): bool;

    public function countAll(BranchId $branchId): int;

    public function countActive(BranchId $branchId): int;

    /**
     * How many customers were first registered at the branch within the range.
     *
     * The range is half-open (`>= start AND < end`) and its bounds are UTC, the
     * same convention every other range query in the project uses. This powers the
     * dashboard's "new customers" figure.
     */
    public function countCreatedBetween(BranchId $branchId, DateRange $range): int;
}
