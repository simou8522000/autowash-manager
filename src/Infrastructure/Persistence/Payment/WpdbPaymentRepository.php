<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Payment;

use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Payment\Exception\PaymentNotFoundException;
use AutoWashManager\Domain\Payment\Exception\PaymentPersistenceException;
use AutoWashManager\Domain\Payment\Payment;
use AutoWashManager\Domain\Payment\PaymentId;
use AutoWashManager\Domain\Payment\PaymentRepositoryInterface;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use wpdb;

/**
 * wpdb-backed payment repository. Branch-scoped, following the Service/Staff/
 * WashBay pattern.
 *
 * A SINGLE-ROW, INSERT-ONLY AGGREGATE. A payment is one row with no child
 * entities and no mutators, so there is no update path and no transaction inside
 * this class — the write is already atomic. The application service opens the
 * write boundary so recorded events are released only after the commit (ADR-010).
 *
 * ORDERING IS DETERMINISTIC. The invoices list sorts by `paid_at DESC` with `id`
 * breaking ties, so a page of payments taken in the same second cannot shuffle
 * between requests and drop or repeat rows.
 *
 * methodTotals() is the only aggregation, and it returns raw minor-unit integers
 * keyed by tender: summing across currencies is meaningless, so the currency is
 * re-attached one layer up where the branch's single currency is known.
 *
 * NO update() AND NO delete() (ADR-018): a correction is a new, reversing
 * payment, never an edit or a removal.
 *
 * @extends AbstractRepository<Payment>
 */
final class WpdbPaymentRepository extends AbstractRepository implements PaymentRepositoryInterface
{
    private const ORDER_BY        = '`paid_at` DESC, `id` DESC';
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        wpdb $wpdb,
        LoggerInterface $logger,
        private readonly PaymentMapper $mapper,
        private readonly EventDispatcherInterface $events,
    ) {
        parent::__construct($wpdb, $logger);
    }

    protected function table(): string
    {
        return Tables::payments();
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): Payment
    {
        return $this->mapper->toEntity($row);
    }

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    /**
     * Inserts the payment, then hands its recorded events to the dispatcher.
     *
     * A payment is immutable, so a persisted one is never written again; only a
     * new payment is inserted. Events are released only after the row is written
     * (ADR-010), and the insert assigns the id first so no event escapes with a
     * zero.
     */
    public function save(Payment $payment): void
    {
        if (!$payment->isPersisted()) {
            $this->insert($payment);
        }

        foreach ($payment->releaseEvents() as $event) {
            $this->events->dispatch($event);
        }
    }

    /**
     * @throws PaymentPersistenceException
     */
    private function insert(Payment $payment): void
    {
        $id = $this->insertRow($this->mapper->toRow($payment), $this->mapper->rowFormats());

        if (null === $id) {
            throw PaymentPersistenceException::writeFailed('insert', $this->wpdb->last_error);
        }

        $payment->assignId(PaymentId::fromInt($id));

        $this->logger->info(
            'Payment recorded.',
            [
                'payment_id' => $id,
                'branch_id'  => $payment->branchId()->toInt(),
            ]
        );
    }

    // -----------------------------------------------------------------------
    // Reading — surrogate key (unscoped)
    // -----------------------------------------------------------------------

    public function get(PaymentId $id): Payment
    {
        $payment = $this->find($id);

        if (null === $payment) {
            throw PaymentNotFoundException::withId($id);
        }

        return $payment;
    }

    public function find(PaymentId $id): ?Payment
    {
        [$where, $params] = $this->unscopedWhere(['`id` = %d'], [$id->toInt()]);

        return $this->fetchEntity($where, $params);
    }

    // -----------------------------------------------------------------------
    // Reading — branch-scoped
    // -----------------------------------------------------------------------

    /**
     * @return PaginatedResult<Payment>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    /**
     * @return PaginatedResult<Payment>
     */
    public function findForBooking(BranchId $branchId, BookingId $bookingId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere(
            ['`booking_id` = %d'],
            [$bookingId->toInt()],
            $branchId
        );

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    /**
     * @return array<string, int>
     */
    public function methodTotals(BranchId $branchId, DateRange $range): array
    {
        [$where, $params] = $this->scopedWhere(
            ['`paid_at` >= %s', '`paid_at` < %s'],
            [
                $range->start->format(self::DATETIME_FORMAT),
                $range->end->format(self::DATETIME_FORMAT),
            ],
            $branchId
        );

        $sql = sprintf(
            'SELECT `method` AS method, COALESCE(SUM(`amount_minor_units`), 0) AS total '
            . 'FROM %s WHERE %s GROUP BY `method`',
            $this->quotedTable(),
            $where
        );

        $prepared = $this->prepare($sql, $params);

        /** @var list<array<string, mixed>> $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $rows = $this->wpdb->get_results($prepared, ARRAY_A);

        $totals = [];

        foreach ($rows as $row) {
            $totals[(string) ($row['method'] ?? '')] = (int) ($row['total'] ?? 0);
        }

        return $totals;
    }

    /**
     * @param list<int> $couponIds
     *
     * @return array<int, int>
     */
    public function revenueByCoupon(BranchId $branchId, array $couponIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $couponIds)));

        if ([] === $ids) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));

        [$where, $params] = $this->scopedWhere(
            [sprintf('`coupon_id` IN (%s)', $placeholders)],
            $ids,
            $branchId
        );

        $sql = sprintf(
            'SELECT `coupon_id` AS coupon_id, COALESCE(SUM(`amount_minor_units`), 0) AS total '
            . 'FROM %s WHERE %s GROUP BY `coupon_id`',
            $this->quotedTable(),
            $where
        );

        $prepared = $this->prepare($sql, $params);

        /** @var list<array<string, mixed>> $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $rows = $this->wpdb->get_results($prepared, ARRAY_A);

        $totals = [];

        foreach ($rows as $row) {
            $totals[(int) ($row['coupon_id'] ?? 0)] = (int) ($row['total'] ?? 0);
        }

        return $totals;
    }
}
