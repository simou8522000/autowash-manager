<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Payment\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * Money has been taken and recorded against a branch (and optionally a booking).
 *
 * Identifiers and the figure only, matching every other event in the system:
 * the payload is mirrored to a public WordPress action and the audit trail, and
 * a listener needing more loads the record by id. The amount travels because a
 * "payment recorded" listener (a receipt sender, a daily-total accumulator) acts
 * on the figure, and it is immutable on a payment so it can never go stale.
 *
 * Recorded at record() time with a zero id; the repository rewrites it with the
 * real id in assignId() once the row exists.
 */
final class PaymentRecorded extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $paymentId,
        public readonly int $branchId,
        public readonly ?int $bookingId,
        public readonly int $amountMinorUnits,
        public readonly string $currencyCode,
        public readonly string $method,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'payment_recorded';
    }

    public function payload(): array
    {
        return [
            'payment_id'         => $this->paymentId,
            'branch_id'          => $this->branchId,
            'booking_id'         => $this->bookingId,
            'amount_minor_units' => $this->amountMinorUnits,
            'currency_code'      => $this->currencyCode,
            'method'             => $this->method,
        ];
    }
}
