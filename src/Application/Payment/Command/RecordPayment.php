<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Payment\Command;

use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Payment\PaymentMethod;
use AutoWashManager\Domain\Shared\Money;
use DateTimeImmutable;

/**
 * The intent to record money taken at a branch.
 *
 * Carries Domain value objects, not raw strings: the amount is already a Money
 * (integer minor units + currency) and the method is already a PaymentMethod, so
 * by the time this reaches the service the input has been validated at the
 * boundary. The booking link is optional — a walk-in pays for unbooked work.
 */
final readonly class RecordPayment
{
    public function __construct(
        public BranchId $branchId,
        public Money $amount,
        public PaymentMethod $method,
        public ?BookingId $bookingId = null,
        public ?string $reference = null,
        public ?string $notes = null,
        public ?DateTimeImmutable $paidAt = null,
    ) {
    }
}
