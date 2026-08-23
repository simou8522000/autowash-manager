<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Rest;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Coupon\Coupon;
use AutoWashManager\Domain\Coupon\CouponId;
use AutoWashManager\Domain\Coupon\Discount;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Rest\Serializer;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * The web-app serializer's one piece of non-trivial presentation logic: a
 * coupon's validity window. endsAt is stored as the EXCLUSIVE upper bound (the
 * midnight after the last valid day), so the label must show the day before it —
 * otherwise a coupon "ends 31 Aug" would read as "30 Aug" or "1 Sep".
 *
 * @covers \AutoWashManager\Rest\Serializer
 */
final class SerializerTest extends TestCase
{
    public function testTheValidityRangeShowsTheInclusiveLastDay(): void
    {
        $coupon = $this->coupon(
            startsAt: new DateTimeImmutable('2026-08-20 00:00:00', new DateTimeZone('UTC')),
            // Exclusive: valid through the end of 31 Aug.
            endsAt: new DateTimeImmutable('2026-09-01 00:00:00', new DateTimeZone('UTC')),
        );

        $this->assertSame('20 Aug → 31 Aug', $this->serialize($coupon)['validity']);
    }

    public function testAnEndOnlyWindowShowsUntilTheLastValidDay(): void
    {
        $coupon = $this->coupon(
            startsAt: null,
            endsAt: new DateTimeImmutable('2026-09-01 00:00:00', new DateTimeZone('UTC')),
        );

        $this->assertSame('Until 31 Aug', $this->serialize($coupon)['validity']);
    }

    public function testNoWindowReadsAsNoExpiry(): void
    {
        $coupon = $this->coupon(startsAt: null, endsAt: null);

        $this->assertSame('No expiry', $this->serialize($coupon)['validity']);
    }

    public function testTheRevenuePassedInIsReported(): void
    {
        $coupon = $this->coupon(startsAt: null, endsAt: null);

        $out = (new Serializer())->coupon(
            $coupon,
            Currency::fromCode('EUR'),
            new DateTimeZone('UTC'),
            Money::fromMinorUnits(62_000, Currency::fromCode('EUR')),
        );

        $this->assertSame(620.0, $out['revenue']);
    }

    // ---------------------------------------------------------------------

    /**
     * @return array{code:string,discount:string,validity:string,uses:int,revenue:float}
     */
    private function serialize(Coupon $coupon): array
    {
        return (new Serializer())->coupon(
            $coupon,
            Currency::fromCode('EUR'),
            new DateTimeZone('UTC'),
            Money::zero(Currency::fromCode('EUR')),
        );
    }

    private function coupon(?DateTimeImmutable $startsAt, ?DateTimeImmutable $endsAt): Coupon
    {
        $coupon = Coupon::create(
            BranchId::fromInt(1),
            'SUMMER',
            Discount::percentage(10),
            $startsAt,
            $endsAt,
        );
        $coupon->assignId(CouponId::fromInt(1));

        return $coupon;
    }
}
