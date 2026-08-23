<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Payment;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Coupon\CouponId;
use AutoWashManager\Domain\Payment\Payment;
use AutoWashManager\Domain\Payment\PaymentMethod;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Infrastructure\Persistence\Payment\PaymentMapper;
use AutoWashManager\Infrastructure\Persistence\Payment\WpdbPaymentRepository;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;

/**
 * Integration tests for the payment repository against a real SQL engine,
 * focused on the coupon attribution added in migration 1.14.0: that a payment's
 * coupon link round-trips, and that revenueByCoupon sums per coupon, scoped to
 * the branch — the query the coupon list's "revenue" figure is built on.
 *
 * @covers \AutoWashManager\Infrastructure\Persistence\Payment\WpdbPaymentRepository
 * @covers \AutoWashManager\Infrastructure\Persistence\Payment\PaymentMapper
 */
final class WpdbPaymentRepositoryIntegrationTest extends IntegrationTestCase
{
    private const BRANCH_A = 1;
    private const BRANCH_B = 2;

    private WpdbPaymentRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new WpdbPaymentRepository(
            $this->wpdb,
            new NullLogger(),
            new PaymentMapper(),
            new RecordingDispatcher(),
        );
    }

    public function testTheCouponLinkRoundTrips(): void
    {
        $payment = Payment::record(
            branchId: BranchId::fromInt(self::BRANCH_A),
            amount: $this->euros(3500),
            method: PaymentMethod::Card,
            couponId: CouponId::fromInt(9),
        );
        $this->repository->save($payment);

        $this->assertSame(9, $this->repository->get($payment->requireId())->couponId()?->toInt());
    }

    public function testACouponlessPaymentStoresNull(): void
    {
        $payment = Payment::record(
            branchId: BranchId::fromInt(self::BRANCH_A),
            amount: $this->euros(1500),
            method: PaymentMethod::Cash,
        );
        $this->repository->save($payment);

        $this->assertNull($this->repository->get($payment->requireId())->couponId());
    }

    public function testRevenueByCouponSumsPerCouponWithinTheBranch(): void
    {
        $this->seed(self::BRANCH_A, 3500, 100);
        $this->seed(self::BRANCH_A, 1500, 100);
        $this->seed(self::BRANCH_A, 2000, 200);
        $this->seed(self::BRANCH_A, 9999, null);          // no coupon — excluded
        $this->seed(self::BRANCH_B, 4000, 100);           // another branch — excluded

        $revenue = $this->repository->revenueByCoupon(BranchId::fromInt(self::BRANCH_A), [100, 200, 300]);

        $this->assertSame(5000, $revenue[100]);
        $this->assertSame(2000, $revenue[200]);
        $this->assertArrayNotHasKey(300, $revenue); // a coupon with no payment is absent
    }

    public function testRevenueByCouponIsEmptyForNoIds(): void
    {
        $this->seed(self::BRANCH_A, 3500, 100);

        $this->assertSame([], $this->repository->revenueByCoupon(BranchId::fromInt(self::BRANCH_A), []));
    }

    // ---------------------------------------------------------------------

    private function seed(int $branch, int $minorUnits, ?int $couponId): void
    {
        $this->repository->save(Payment::record(
            branchId: BranchId::fromInt($branch),
            amount: $this->euros($minorUnits),
            method: PaymentMethod::Card,
            couponId: null !== $couponId ? CouponId::fromInt($couponId) : null,
        ));
    }

    private function euros(int $minorUnits): Money
    {
        return Money::fromMinorUnits($minorUnits, Currency::fromCode('EUR'));
    }
}
