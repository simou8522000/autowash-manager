<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Coupon;

use AutoWashManager\Application\Coupon\Command\CreateCoupon;
use AutoWashManager\Application\Coupon\Command\RedeemCoupon;
use AutoWashManager\Application\Coupon\Exception\CouponValidationException;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Coupon\Coupon;
use AutoWashManager\Domain\Coupon\CouponId;
use AutoWashManager\Domain\Coupon\CouponRepositoryInterface;
use AutoWashManager\Domain\Coupon\Exception\CouponNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Application service for a branch's coupons.
 *
 * ORCHESTRATION ONLY, mirroring WashBayService. The aggregate keeps the rules it
 * can enforce with its own data (code normalisation, valid window,
 * redeemable-now). This service adds the cross-aggregate ones:
 *
 * 1. THE BRANCH must exist and be active before a coupon is issued.
 * 2. CODE UNIQUENESS across the branch's active coupons, via activeCodeExists.
 *
 * Every write runs inside transactional() so recorded events are released only
 * after the commit (ADR-010). Depends only on Domain and Core contracts.
 */
final class CouponService
{
    public function __construct(
        private readonly CouponRepositoryInterface $coupons,
        private readonly BranchRepositoryInterface $branches,
        private readonly TransactionInterface $transactions,
    ) {
    }

    /**
     * Issues a coupon.
     *
     * @throws BranchNotFoundException    When the branch does not exist.
     * @throws CouponValidationException  When the branch is inactive or the code
     *                                    is taken by an active coupon.
     * @throws InvalidValueException      When the aggregate rejects a field.
     */
    public function create(CreateCoupon $command): CouponId
    {
        $this->assertBranchAcceptsCoupons($command->branchId);

        $coupon = Coupon::create(
            branchId: $command->branchId,
            code: $command->code,
            discount: $command->discount,
            startsAt: $command->startsAt,
            endsAt: $command->endsAt,
        );

        $this->assertCodeIsFree($command->branchId, $coupon->code());

        $this->transactions->transactional(function () use ($coupon): void {
            $this->coupons->save($coupon);
        });

        return $coupon->requireId();
    }

    /**
     * Records one redemption of a coupon.
     *
     * @throws CouponNotFoundException
     * @throws InvalidValueException When the coupon is not redeemable now.
     */
    public function redeem(RedeemCoupon $command): void
    {
        $coupon = $this->coupons->get($command->couponId);

        $coupon->recordRedemption();

        $this->transactions->transactional(function () use ($coupon): void {
            $this->coupons->save($coupon);
        });
    }

    /**
     * A branch's coupons, newest first.
     *
     * @return PaginatedResult<Coupon>
     */
    public function list(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        return $this->coupons->findAll($branchId, $pagination);
    }

    /**
     * @throws CouponNotFoundException
     */
    public function get(CouponId $id): Coupon
    {
        return $this->coupons->get($id);
    }

    private function assertBranchAcceptsCoupons(BranchId $branchId): void
    {
        if (!$this->branches->get($branchId)->isActive()) {
            throw CouponValidationException::branchInactive($branchId);
        }
    }

    private function assertCodeIsFree(BranchId $branchId, string $code): void
    {
        if ($this->coupons->activeCodeExists($branchId, $code)) {
            throw CouponValidationException::duplicateActiveCode($branchId, $code);
        }
    }
}
