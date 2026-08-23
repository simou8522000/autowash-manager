<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Payment;

use AutoWashManager\Application\Payment\Command\RecordPayment;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Payment\Payment;
use AutoWashManager\Domain\Payment\PaymentId;
use AutoWashManager\Domain\Payment\PaymentMethod;
use AutoWashManager\Domain\Payment\PaymentRepositoryInterface;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * The Payments module's application service.
 *
 * WRITE boundary: record() builds the aggregate, then saves it inside one
 * transaction so the recorded event is released only after the commit (ADR-010).
 * A payment is a single row, but the boundary is still opened here rather than in
 * the repository, so the event-release rule holds identically to every other
 * module.
 *
 * READ side: the invoices list and the money-screen summary. summary() pairs the
 * repository's per-tender minor-unit totals with the branch's single currency to
 * make Money — the currency is applied here, never guessed in the repository,
 * because summing across currencies is meaningless.
 */
final class PaymentService
{
    public function __construct(
        private readonly PaymentRepositoryInterface $payments,
        private readonly TransactionInterface $transactions,
    ) {
    }

    public function record(RecordPayment $command): PaymentId
    {
        $payment = Payment::record(
            branchId: $command->branchId,
            amount: $command->amount,
            method: $command->method,
            bookingId: $command->bookingId,
            couponId: $command->couponId,
            reference: $command->reference,
            notes: $command->notes,
            paidAt: $command->paidAt,
        );

        $this->transactions->transactional(function () use ($payment): void {
            $this->payments->save($payment);
        });

        return $payment->requireId();
    }

    /**
     * A branch's payments, most recent first.
     *
     * @return PaginatedResult<Payment>
     */
    public function invoices(Branch $branch, Pagination $pagination): PaginatedResult
    {
        return $this->payments->findAll($branch->requireId(), $pagination);
    }

    /**
     * The branch's takings over a range: grand total plus the split by tender,
     * every figure in the branch's currency.
     */
    public function summary(Branch $branch, DateRange $range): PaymentsSummary
    {
        $currency = $branch->currency();
        $totals   = $this->payments->methodTotals($branch->requireId(), $range);

        $byMethod = [];
        $grand    = 0;

        foreach (PaymentMethod::cases() as $method) {
            $minor                    = $totals[$method->value] ?? 0;
            $byMethod[$method->value] = Money::fromMinorUnits($minor, $currency);
            $grand                   += $minor;
        }

        return new PaymentsSummary(Money::fromMinorUnits($grand, $currency), $byMethod);
    }

    /**
     * Lifetime revenue attributed to each of the given coupons, in the branch's
     * currency, keyed by coupon id. A coupon with no attributed payment is absent.
     * The currency is applied here — the repository returns bare minor units.
     *
     * @param list<int> $couponIds
     *
     * @return array<int, Money>
     */
    public function revenueByCoupon(Branch $branch, array $couponIds): array
    {
        $currency = $branch->currency();
        $totals   = $this->payments->revenueByCoupon($branch->requireId(), $couponIds);

        $revenue = [];
        foreach ($totals as $couponId => $minor) {
            $revenue[$couponId] = Money::fromMinorUnits($minor, $currency);
        }

        return $revenue;
    }
}
