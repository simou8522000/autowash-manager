<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Payment;

use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Persistence contract for payments.
 *
 * SCOPING:
 *   - find()/get() by PaymentId are UNSCOPED — the surrogate id is globally
 *     unique and cannot leak a list.
 *   - Every collection and total is BRANCH-SCOPED.
 *
 * NO update() AND NO delete(). A payment is immutable once recorded and is never
 * removed (ADR-018): a correction is a new, reversing payment. The aggregate has
 * no mutators, so the repository has no update path — save() only ever inserts.
 *
 * methodTotals() is the money screen's one aggregation: minor-unit sums grouped
 * by tender over a range. It returns raw integers keyed by PaymentMethod value,
 * because summing across currencies is meaningless — the application layer pairs
 * the totals with the branch's single currency to make Money.
 */
interface PaymentRepositoryInterface
{
    /**
     * Inserts the payment, then dispatches its recorded events (ADR-010). On
     * insert the generated id is assigned back to the aggregate. A payment that
     * is already persisted is not written again.
     */
    public function save(Payment $payment): void;

    /**
     * @throws Exception\PaymentNotFoundException
     */
    public function get(PaymentId $id): Payment;

    public function find(PaymentId $id): ?Payment;

    /**
     * A branch's payments, most recent first — the invoices/transactions list.
     *
     * @return PaginatedResult<Payment>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult;

    /**
     * A booking's payments, most recent first.
     *
     * @return PaginatedResult<Payment>
     */
    public function findForBooking(BranchId $branchId, BookingId $bookingId, Pagination $pagination): PaginatedResult;

    /**
     * Total taken per tender in the range, as minor-unit integers keyed by
     * PaymentMethod value. Tenders with no payment in the range are absent.
     *
     * @return array<string, int>
     */
    public function methodTotals(BranchId $branchId, DateRange $range): array;

    /**
     * Lifetime revenue attributed to each of the given coupons at the branch, as
     * minor-unit integers keyed by coupon id. A coupon with no attributed payment
     * is absent from the result; an empty id list returns an empty array.
     *
     * The currency is re-attached one layer up, exactly as methodTotals(): the
     * branch has one currency, so summing its minor units is safe, but the
     * repository never invents a Currency.
     *
     * @param list<int> $couponIds
     *
     * @return array<int, int>
     */
    public function revenueByCoupon(BranchId $branchId, array $couponIds): array;
}
