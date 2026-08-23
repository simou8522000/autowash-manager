<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Payment;

use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Coupon\CouponId;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Payment\Event\PaymentRecorded;
use AutoWashManager\Domain\Payment\Payment;
use AutoWashManager\Domain\Payment\PaymentId;
use AutoWashManager\Domain\Payment\PaymentMethod;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Recording, validation, identity, immutability and the recorded event.
 *
 * @covers \AutoWashManager\Domain\Payment\Payment
 */
final class PaymentTest extends TestCase
{
    private const BRANCH = 1;

    public function testANewPaymentIsNotPersistedAndCarriesItsFigures(): void
    {
        $payment = $this->record(3500, PaymentMethod::Card);

        $this->assertFalse($payment->isPersisted());
        $this->assertNull($payment->id());
        $this->assertSame(3500, $payment->amount()->minorUnits);
        $this->assertSame(PaymentMethod::Card, $payment->method());
    }

    public function testRecordingAPaymentRecordsThePaymentRecordedEvent(): void
    {
        $payment = $this->record(3500, PaymentMethod::Cash);

        $events = $payment->releaseEvents();

        $this->assertCount(1, $events);
        $this->assertInstanceOf(PaymentRecorded::class, $events[0]);
        $this->assertSame(3500, $events[0]->amountMinorUnits);
        $this->assertSame('cash', $events[0]->method);
        $this->assertSame('EUR', $events[0]->currencyCode);
    }

    public function testANonPositiveAmountIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->record(0, PaymentMethod::Cash);
    }

    public function testAssigningTheIdBackfillsTheCreationEvent(): void
    {
        $payment = $this->record(3500, PaymentMethod::Online);

        $payment->assignId(PaymentId::fromInt(42));

        $events = $payment->releaseEvents();
        $this->assertInstanceOf(PaymentRecorded::class, $events[0]);
        $this->assertSame(42, $events[0]->paymentId);
        $this->assertSame(42, $payment->requireId()->toInt());
    }

    public function testAnAssignedIdCannotBeReassigned(): void
    {
        $payment = $this->record(3500, PaymentMethod::Cash);
        $payment->assignId(PaymentId::fromInt(1));

        $this->expectException(InvalidValueException::class);
        $payment->assignId(PaymentId::fromInt(2));
    }

    public function testTheBookingLinkIsOptionalAndPreserved(): void
    {
        $withBooking = Payment::record(
            branchId: BranchId::fromInt(self::BRANCH),
            amount: $this->euros(3500),
            method: PaymentMethod::Card,
            bookingId: BookingId::fromInt(7),
        );

        $this->assertNotNull($withBooking->bookingId());
        $this->assertSame(7, $withBooking->bookingId()?->toInt());
        $this->assertNull($this->record(3500, PaymentMethod::Card)->bookingId());
    }

    public function testTheCouponLinkIsOptionalAndPreserved(): void
    {
        $withCoupon = Payment::record(
            branchId: BranchId::fromInt(self::BRANCH),
            amount: $this->euros(3500),
            method: PaymentMethod::Card,
            couponId: CouponId::fromInt(9),
        );

        $this->assertSame(9, $withCoupon->couponId()?->toInt());
        $this->assertNull($this->record(3500, PaymentMethod::Card)->couponId());
    }

    public function testReferenceAndNotesAreTrimmedAndEmptyBecomesNull(): void
    {
        $payment = Payment::record(
            branchId: BranchId::fromInt(self::BRANCH),
            amount: $this->euros(3500),
            method: PaymentMethod::Card,
            reference: '  TXN-1  ',
            notes: '   ',
        );

        $this->assertSame('TXN-1', $payment->reference());
        $this->assertNull($payment->notes());
    }

    // ---------------------------------------------------------------------

    private function record(int $minorUnits, PaymentMethod $method): Payment
    {
        return Payment::record(
            branchId: BranchId::fromInt(self::BRANCH),
            amount: $this->euros($minorUnits),
            method: $method,
            now: new DateTimeImmutable('2026-08-20 10:00:00', new DateTimeZone('UTC')),
        );
    }

    private function euros(int $minorUnits): Money
    {
        return Money::fromMinorUnits($minorUnits, Currency::fromCode('EUR'));
    }
}
