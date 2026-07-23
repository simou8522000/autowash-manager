<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Booking;

use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingRepositoryInterface;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Booking\Exception\BookingNotFoundException;
use AutoWashManager\Domain\Booking\Exception\BookingPersistenceException;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Vehicle\VehicleId;
use wpdb;

/**
 * wpdb-backed booking repository. Branch-scoped, following the Vehicle pattern,
 * with the one structural difference that defines this module: a booking spans
 * TWO tables.
 *
 * ATOMICITY. save() wraps the parent write and the line synchronisation in a
 * transaction of its own. The application service already opens one, and nesting
 * is depth-counted (TransactionManager), so this costs nothing there — but it
 * means the aggregate can never be half-written even if a future caller uses the
 * repository directly. A booking whose row saved but whose lines did not would
 * have a total that disagrees with its own line-up, which is exactly the class of
 * corruption this module must not permit.
 *
 * EVENTS AFTER COMMIT. releaseEvents() is called only once the transactional
 * block has returned, so a failed write leaves the events on the aggregate and
 * dispatches nothing. The DeferringEventDispatcher then holds them until the
 * OUTERMOST transaction commits (ADR-010).
 *
 * READING IS ALWAYS WHOLE. Every read returns the aggregate with its lines
 * loaded. Single reads cost two queries; a page costs three regardless of page
 * size, because the lines for the whole page are fetched in one batched query
 * rather than one query per booking.
 *
 * NO delete(). Consistent with ADR-018 — a booking that did not happen is
 * Cancelled or NoShow. The DELETE statements in this class remove obsolete CHILD
 * LINES during synchronisation; they never remove a booking.
 *
 * @extends AbstractRepository<Booking>
 */
final class WpdbBookingRepository extends AbstractRepository implements BookingRepositoryInterface
{
    private const ORDER_BY = '`scheduled_start` ASC, `id` ASC';

    public function __construct(
        wpdb $wpdb,
        LoggerInterface $logger,
        private readonly BookingMapper $mapper,
        private readonly EventDispatcherInterface $events,
        private readonly TransactionInterface $transactions,
    ) {
        parent::__construct($wpdb, $logger);
    }

    protected function table(): string
    {
        return Tables::bookings();
    }

    private function linesTable(): string
    {
        return Tables::bookingItems();
    }

    private function quotedLinesTable(): string
    {
        return '`' . str_replace('`', '', $this->linesTable()) . '`';
    }

    /**
     * Single-entity hydration: loads this booking's lines, then builds it.
     *
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): Booking
    {
        $id = (int) ($row['id'] ?? 0);

        return $this->mapper->toEntity($row, $this->loadLines([$id])[$id] ?? []);
    }

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    public function save(Booking $booking): void
    {
        $this->transactions->transactional(function () use ($booking): void {
            $booking->isPersisted() ? $this->update($booking) : $this->insert($booking);

            $this->syncLines($booking);
        });

        // Only now — the write succeeded. A failure above leaves the events on
        // the aggregate and dispatches nothing.
        foreach ($booking->releaseEvents() as $event) {
            $this->events->dispatch($event);
        }
    }

    /**
     * @throws BookingPersistenceException
     */
    private function insert(Booking $booking): void
    {
        $id = $this->insertRow($this->mapper->toRow($booking), $this->mapper->rowFormats());

        if (null === $id) {
            throw BookingPersistenceException::writeFailed('insert', $this->wpdb->last_error);
        }

        $booking->assignId(BookingId::fromInt($id));

        $this->logger->info(
            'Booking created.',
            [
                'booking_id'  => $id,
                'branch_id'   => $booking->branchId()->toInt(),
                'customer_id' => $booking->customerId()->toInt(),
                'vehicle_id'  => $booking->vehicleId()->toInt(),
            ]
        );
    }

    /**
     * @throws BookingPersistenceException
     */
    private function update(Booking $booking): void
    {
        $id = $booking->requireId();

        $updated = $this->updateById(
            $id->toInt(),
            $this->mapper->toUpdateRow($booking),
            $this->mapper->updateFormats()
        );

        if (!$updated) {
            throw BookingPersistenceException::writeFailed('update', $this->wpdb->last_error);
        }

        $this->logger->info('Booking updated.', ['booking_id' => $id->toInt()]);
    }

    /**
     * Synchronises the child lines to match the aggregate exactly.
     *
     * MATCHED ON POSITION, NOT ON IDENTITY. A BookingLine deliberately has no id
     * (it is never referenced from outside its booking), so there is no key to
     * diff on except its place in the ordered list. Position is stable and
     * meaningful: the operator's chosen order is part of what is being saved.
     *
     * The result is a true three-way synchronisation rather than a
     * delete-everything-and-reinsert:
     *
     *   position < existing count  →  UPDATE the row in place
     *   position >= existing count →  INSERT a new row
     *   surplus rows beyond the new count → DELETE
     *
     * This keeps the write proportional to what actually changed, and leaves row
     * ids stable for the lines that did not move — which matters the moment
     * anything (a report, an export) starts referencing them.
     *
     * @throws BookingPersistenceException
     */
    private function syncLines(Booking $booking): void
    {
        $bookingId = $booking->requireId()->toInt();
        $branchId  = $booking->branchId()->toInt();
        $lines     = $booking->lines();

        $existingIds = $this->existingLineIds($bookingId);

        foreach ($lines as $position => $line) {
            if (isset($existingIds[$position])) {
                $this->updateLine($existingIds[$position], $position, $line);

                continue;
            }

            $this->insertLine($bookingId, $branchId, $position, $line);
        }

        $this->deleteLinesFrom($bookingId, count($lines));
    }

    /**
     * Existing line row ids for a booking, keyed by position.
     *
     * @return array<int, int>
     */
    private function existingLineIds(int $bookingId): array
    {
        $sql = sprintf(
            'SELECT `id`, `position` FROM %s WHERE `booking_id` = %%d ORDER BY `position` ASC',
            $this->quotedLinesTable()
        );

        /** @var list<array<string, mixed>> $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $rows = $this->wpdb->get_results($this->prepare($sql, [$bookingId]), ARRAY_A);

        $byPosition = [];

        foreach ($rows as $row) {
            $byPosition[(int) ($row['position'] ?? 0)] = (int) ($row['id'] ?? 0);
        }

        return $byPosition;
    }

    /**
     * @throws BookingPersistenceException
     */
    private function insertLine(int $bookingId, int $branchId, int $position, BookingLine $line): void
    {
        $result = $this->wpdb->insert(
            $this->linesTable(),
            $this->mapper->lineToRow($bookingId, $branchId, $position, $line),
            $this->mapper->lineFormats()
        );

        if (false === $result) {
            throw BookingPersistenceException::lineWriteFailed('insert', $position, $this->wpdb->last_error);
        }
    }

    /**
     * @throws BookingPersistenceException
     */
    private function updateLine(int $lineId, int $position, BookingLine $line): void
    {
        $result = $this->wpdb->update(
            $this->linesTable(),
            $this->mapper->lineToUpdateRow($line),
            ['id' => $lineId],
            $this->mapper->lineUpdateFormats(),
            ['%d']
        );

        if (false === $result) {
            throw BookingPersistenceException::lineWriteFailed('update', $position, $this->wpdb->last_error);
        }
    }

    /**
     * Removes surplus lines — those at a position the aggregate no longer has.
     *
     * This is child-row synchronisation, not aggregate deletion: no booking is
     * ever removed by this repository.
     */
    private function deleteLinesFrom(int $bookingId, int $firstSurplusPosition): void
    {
        $sql = sprintf(
            'DELETE FROM %s WHERE `booking_id` = %%d AND `position` >= %%d',
            $this->quotedLinesTable()
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $this->wpdb->query($this->prepare($sql, [$bookingId, $firstSurplusPosition]));
    }

    // -----------------------------------------------------------------------
    // Reading — surrogate key (unscoped)
    // -----------------------------------------------------------------------

    public function get(BookingId $id): Booking
    {
        $booking = $this->find($id);

        if (null === $booking) {
            throw BookingNotFoundException::withId($id);
        }

        return $booking;
    }

    public function find(BookingId $id): ?Booking
    {
        [$where, $params] = $this->unscopedWhere(['`id` = %d'], [$id->toInt()]);

        return $this->fetchEntity($where, $params);
    }

    // -----------------------------------------------------------------------
    // Reading — branch-scoped
    // -----------------------------------------------------------------------

    public function referenceExists(BranchId $branchId, BookingReference $reference): bool
    {
        [$where, $params] = $this->scopedWhere(['`reference` = %s'], [$reference->value], $branchId);

        return $this->existsWhere($where, $params);
    }

    public function findByReference(BranchId $branchId, BookingReference $reference): ?Booking
    {
        [$where, $params] = $this->scopedWhere(['`reference` = %s'], [$reference->value], $branchId);

        return $this->fetchEntity($where, $params);
    }

    /**
     * @return PaginatedResult<Booking>
     */
    public function findForCustomer(
        BranchId $branchId,
        CustomerId $customerId,
        Pagination $pagination,
    ): PaginatedResult {
        [$where, $params] = $this->scopedWhere(['`customer_id` = %d'], [$customerId->toInt()], $branchId);

        return $this->page($where, $params, $pagination);
    }

    /**
     * @return PaginatedResult<Booking>
     */
    public function findForVehicle(
        BranchId $branchId,
        VehicleId $vehicleId,
        Pagination $pagination,
    ): PaginatedResult {
        [$where, $params] = $this->scopedWhere(['`vehicle_id` = %d'], [$vehicleId->toInt()], $branchId);

        return $this->page($where, $params, $pagination);
    }

    /**
     * @return PaginatedResult<Booking>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        return $this->page($where, $params, $pagination);
    }

    /**
     * The defining query (ADR-001).
     *
     * The range is half-open on the start instant, matching DateRange's own
     * semantics: a booking starting exactly at the range end belongs to the next
     * window, not this one.
     *
     * @param list<BookingStatus> $statuses
     *
     * @return PaginatedResult<Booking>
     */
    public function findScheduledBetween(
        BranchId $branchId,
        array $statuses,
        DateRange $range,
        Pagination $pagination,
    ): PaginatedResult {
        $conditions = ['`scheduled_start` >= %s', '`scheduled_start` < %s'];
        $params     = [
            $range->start->format(BookingMapper::DATETIME_FORMAT),
            $range->end->format(BookingMapper::DATETIME_FORMAT),
        ];

        if ($statuses !== []) {
            $conditions[] = sprintf(
                '`status` IN (%s)',
                implode(', ', array_fill(0, count($statuses), '%s'))
            );

            foreach ($statuses as $status) {
                $params[] = $status->value;
            }
        }

        [$where, $bound] = $this->scopedWhere($conditions, $params, $branchId);

        return $this->page($where, $bound, $pagination);
    }

    public function countAll(BranchId $branchId): int
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        return $this->countWhere($where, $params);
    }

    public function countForCustomer(BranchId $branchId, CustomerId $customerId): int
    {
        [$where, $params] = $this->scopedWhere(['`customer_id` = %d'], [$customerId->toInt()], $branchId);

        return $this->countWhere($where, $params);
    }

    // -----------------------------------------------------------------------
    // Paged reading with batched lines
    // -----------------------------------------------------------------------

    /**
     * Fetches a page of bookings, loading every line for the whole page in ONE
     * additional query.
     *
     * The base class's fetchPage() hydrates row by row, which for a two-table
     * aggregate would issue a lines query per booking — the classic N+1, and it
     * would land squarely on the calendar screen where pages are largest. So the
     * page is assembled here instead: one query for the rows, one for all their
     * lines, one for the count.
     *
     * @param list<scalar> $params
     *
     * @return PaginatedResult<Booking>
     */
    private function page(string $whereSql, array $params, Pagination $pagination): PaginatedResult
    {
        $sql = sprintf(
            'SELECT * FROM %s WHERE %s ORDER BY %s LIMIT %%d OFFSET %%d',
            $this->quotedTable(),
            $whereSql,
            self::ORDER_BY
        );

        $prepared = $this->prepare($sql, [...$params, $pagination->perPage, $pagination->offset]);

        /** @var list<array<string, mixed>> $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $prepared is the return of prepare().
        $rows = $this->wpdb->get_results($prepared, ARRAY_A);

        $ids = [];

        foreach ($rows as $row) {
            $ids[] = (int) ($row['id'] ?? 0);
        }

        $linesByBooking = $this->loadLines($ids);

        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->mapper->toEntity($row, $linesByBooking[(int) ($row['id'] ?? 0)] ?? []);
        }

        return PaginatedResult::of($items, $this->countWhere($whereSql, $params), $pagination);
    }

    /**
     * Loads the lines for a set of bookings in a single query, grouped by
     * booking id and ordered by position.
     *
     * @param list<int> $bookingIds
     *
     * @return array<int, list<BookingLine>>
     */
    private function loadLines(array $bookingIds): array
    {
        $bookingIds = array_values(array_unique(array_filter($bookingIds, static fn (int $id): bool => $id > 0)));

        if ($bookingIds === []) {
            return [];
        }

        $sql = sprintf(
            'SELECT * FROM %s WHERE `booking_id` IN (%s) ORDER BY `booking_id` ASC, `position` ASC',
            $this->quotedLinesTable(),
            implode(', ', array_fill(0, count($bookingIds), '%d'))
        );

        /** @var list<array<string, mixed>> $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $rows = $this->wpdb->get_results($this->prepare($sql, $bookingIds), ARRAY_A);

        $grouped = [];

        foreach ($rows as $row) {
            $grouped[(int) ($row['booking_id'] ?? 0)][] = $this->mapper->toLine($row);
        }

        return $grouped;
    }
}
