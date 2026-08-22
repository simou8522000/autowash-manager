<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Coupon;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Persistence contract for coupons. Follows the Service/WashBay scoping rule.
 *
 * SCOPING:
 *   - find()/get() by CouponId are UNSCOPED — the surrogate id is globally
 *     unique.
 *   - Every collection and business-key query is BRANCH-SCOPED.
 *
 * NO delete() (ADR-018). A withdrawn coupon is deactivated; its usage history
 * survives.
 *
 * activeCodeExists() enforces "no two ACTIVE coupons at a branch share a code",
 * which a database UNIQUE cannot express (a withdrawn code must be reusable).
 * findByCode() resolves a typed code to the coupon for redemption.
 */
interface CouponRepositoryInterface
{
    /**
     * Inserts or updates, then dispatches the entity's recorded events (ADR-010).
     * On insert the generated id is assigned back to the aggregate.
     */
    public function save(Coupon $coupon): void;

    /**
     * @throws Exception\CouponNotFoundException
     */
    public function get(CouponId $id): Coupon;

    public function find(CouponId $id): ?Coupon;

    /**
     * The coupon with this code at the branch (case-insensitive), or null.
     */
    public function findByCode(BranchId $branchId, string $code): ?Coupon;

    /**
     * Whether an ACTIVE coupon already holds this code at the branch, optionally
     * ignoring one coupon (so an edit can check without matching itself).
     */
    public function activeCodeExists(BranchId $branchId, string $code, ?CouponId $excluding = null): bool;

    /**
     * Every coupon, withdrawn ones included — the admin list, newest first.
     *
     * @return PaginatedResult<Coupon>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult;
}
