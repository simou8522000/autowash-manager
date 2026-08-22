<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Coupon;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Coupon\Coupon;
use AutoWashManager\Domain\Coupon\CouponId;
use AutoWashManager\Domain\Coupon\CouponStatus;
use AutoWashManager\Domain\Coupon\Discount;
use AutoWashManager\Domain\Coupon\Event\CouponCreated;
use AutoWashManager\Domain\Coupon\Event\CouponRedeemed;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Creation, code normalisation, the validity window, redemption and lifecycle.
 *
 * @covers \AutoWashManager\Domain\Coupon\Coupon
 * @covers \AutoWashManager\Domain\Coupon\Discount
 */
final class CouponTest extends TestCase
{
    public function testANewCouponIsActiveWithAnUpperCasedCode(): void
    {
        $coupon = Coupon::create(BranchId::fromInt(1), '  summer20 ', Discount::percentage(20));

        $this->assertSame('SUMMER20', $coupon->code());
        $this->assertSame(CouponStatus::Active, $coupon->status());
        $this->assertSame(0, $coupon->timesUsed());
        $this->assertInstanceOf(CouponCreated::class, $coupon->releaseEvents()[0]);
    }

    public function testAnEmptyCodeIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        Coupon::create(BranchId::fromInt(1), '   ', Discount::percentage(10));
    }

    public function testAWindowThatEndsBeforeItStartsIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        Coupon::create(
            BranchId::fromInt(1),
            'X',
            Discount::fixed(500),
            new DateTimeImmutable('2026-08-31', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-08-20', new DateTimeZone('UTC')),
        );
    }

    public function testPercentageMustBeWithinRange(): void
    {
        $this->expectException(InvalidValueException::class);
        Discount::percentage(150);
    }

    public function testValidityWindowGovernsRedeemability(): void
    {
        $coupon = Coupon::create(
            BranchId::fromInt(1),
            'AUG',
            Discount::percentage(10),
            new DateTimeImmutable('2026-08-20 00:00:00', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-08-31 00:00:00', new DateTimeZone('UTC')),
        );

        $this->assertFalse($coupon->isValidAt(new DateTimeImmutable('2026-08-19 12:00', new DateTimeZone('UTC'))));
        $this->assertTrue($coupon->isValidAt(new DateTimeImmutable('2026-08-25 12:00', new DateTimeZone('UTC'))));
        $this->assertFalse($coupon->isValidAt(new DateTimeImmutable('2026-09-01 12:00', new DateTimeZone('UTC'))));
    }

    public function testRedeemingWithinTheWindowIncrementsUsageAndRecordsAnEvent(): void
    {
        $coupon = $this->persistedOpenCoupon();
        $coupon->releaseEvents();

        $coupon->recordRedemption(new DateTimeImmutable('2026-08-25 10:00', new DateTimeZone('UTC')));

        $this->assertSame(1, $coupon->timesUsed());
        $events = $coupon->releaseEvents();
        $this->assertInstanceOf(CouponRedeemed::class, $events[0]);
        $this->assertSame(1, $events[0]->timesUsed);
    }

    public function testRedeemingAWithdrawnCouponIsRejected(): void
    {
        $coupon = $this->persistedOpenCoupon();
        $coupon->deactivate();

        $this->expectException(InvalidValueException::class);
        $coupon->recordRedemption(new DateTimeImmutable('2026-08-25 10:00', new DateTimeZone('UTC')));
    }

    // ---------------------------------------------------------------------

    private function persistedOpenCoupon(): Coupon
    {
        $coupon = Coupon::create(
            BranchId::fromInt(1),
            'OPEN',
            Discount::fixed(1000),
            null,
            null,
        );
        $coupon->assignId(CouponId::fromInt(1));

        return $coupon;
    }
}
