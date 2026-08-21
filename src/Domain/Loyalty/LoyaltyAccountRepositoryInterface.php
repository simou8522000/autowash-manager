<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Loyalty;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Persistence contract for loyalty accounts.
 *
 * SCOPING:
 *   - find()/get() by LoyaltyAccountId are UNSCOPED — the surrogate id is
 *     globally unique.
 *   - Every collection and business-key query is BRANCH-SCOPED.
 *
 * NO delete() (ADR-018). An account accumulates a points history and is not
 * removed.
 *
 * findByCustomer() backs the one-account-per-customer rule: the application layer
 * calls it before opening an account. The rule is enforced there rather than by a
 * database UNIQUE so the check produces a clear domain error rather than a write
 * failure, consistent with how the duplicate-name rules are handled.
 */
interface LoyaltyAccountRepositoryInterface
{
    /**
     * Inserts or updates, then dispatches the entity's recorded events (ADR-010).
     * On insert the generated id is assigned back to the aggregate.
     */
    public function save(LoyaltyAccount $account): void;

    /**
     * @throws Exception\LoyaltyAccountNotFoundException
     */
    public function get(LoyaltyAccountId $id): LoyaltyAccount;

    public function find(LoyaltyAccountId $id): ?LoyaltyAccount;

    /**
     * The customer's account at the branch, or null when they have none.
     */
    public function findByCustomer(BranchId $branchId, CustomerId $customerId): ?LoyaltyAccount;

    /**
     * A branch's accounts, highest balance first — the members list.
     *
     * @return PaginatedResult<LoyaltyAccount>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult;
}
