<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Reporting;

use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Reporting\CustomerLifetimeStats;
use AutoWashManager\Domain\Reporting\CustomerRevenue;
use AutoWashManager\Domain\Reporting\PeriodRevenue;
use AutoWashManager\Domain\Reporting\ReportingRepositoryInterface;
use AutoWashManager\Domain\Reporting\ReportPeriod;
use AutoWashManager\Domain\Reporting\RevenueTotals;
use AutoWashManager\Domain\Reporting\ServiceRevenue;
use AutoWashManager\Domain\Reporting\StatusCounts;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Money;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

/**
 * SQL-aggregating reporting reads over the bookings and booking-items tables.
 *
 * It extends AbstractRepository purely to reuse the shared SQL mechanics —
 * prepare(), scopedWhere(), quotedTable() — rather than duplicate the single,
 * carefully-annotated point where statements are prepared. Its primary table is
 * `bookings`; the top-services query additionally joins `booking_items`, whose
 * name it takes from Tables so nothing here hard-codes a table string.
 *
 * IT NEVER HYDRATES AN ENTITY. Every method returns a read model or a scalar, so
 * the abstract hydrate() is unreachable and guards itself with an exception — a
 * booking is loaded through the booking repository, never here.
 *
 * PORTABILITY. Every expression used — SUM, AVG, COUNT, ROUND, COALESCE, SUBSTR,
 * MAX, COUNT(DISTINCT ...), GROUP BY, comparison of `Y-m-d H:i:s` strings — is
 * shared identically by MySQL and SQLite, so the integration suite exercises the
 * real SQL against SQLite. Nothing here uses a timezone-aware datetime function,
 * because none is common to both engines; that is the reason period buckets are
 * UTC (ReportPeriod).
 *
 * DATES ARE COMPARED AS STRINGS. `scheduled_start` is stored as `Y-m-d H:i:s`,
 * and the range bounds are formatted the same way, so `>= %s AND < %s` is a
 * lexicographic comparison that is also a chronological one — the same technique
 * the booking repository's own range query uses.
 *
 * @extends AbstractRepository<object>
 */
final class WpdbReportingRepository extends AbstractRepository implements ReportingRepositoryInterface
{
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    protected function table(): string
    {
        return Tables::bookings();
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): object
    {
        throw new LogicException(
            'The reporting repository returns read models, not entities; a booking is loaded '
            . 'through BookingRepositoryInterface.'
        );
    }

    public function completedRevenue(BranchId $branchId, DateRange $range, Currency $currency): RevenueTotals
    {
        [$where, $params] = $this->completedInRange($branchId, $range);

        $sql = sprintf(
            'SELECT COUNT(*) AS c, COALESCE(SUM(`total_minor_units`), 0) AS s, '
            . 'COALESCE(ROUND(AVG(`total_minor_units`)), 0) AS a FROM %s WHERE %s',
            $this->quotedTable(),
            $where
        );

        /** @var array<string, mixed>|null $row */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $row = $this->wpdb->get_row($this->prepare($sql, $params), ARRAY_A);

        if (null === $row) {
            return RevenueTotals::empty(Money::zero($currency));
        }

        return new RevenueTotals(
            completedCount: (int) ($row['c'] ?? 0),
            completedRevenue: Money::fromMinorUnits((int) ($row['s'] ?? 0), $currency),
            averageValue: Money::fromMinorUnits((int) ($row['a'] ?? 0), $currency),
        );
    }

    public function countsByStatus(BranchId $branchId, DateRange $range): StatusCounts
    {
        [$where, $params] = $this->scopedWhere(
            ['`scheduled_start` >= %s', '`scheduled_start` < %s'],
            $this->rangeParams($range),
            $branchId
        );

        $sql = sprintf(
            'SELECT `status` AS status, COUNT(*) AS c FROM %s WHERE %s GROUP BY `status`',
            $this->quotedTable(),
            $where
        );

        /** @var list<array<string, mixed>> $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $rows = $this->wpdb->get_results($this->prepare($sql, $params), ARRAY_A);

        $counts = [];

        foreach ($rows as $row) {
            $counts[(string) ($row['status'] ?? '')] = (int) ($row['c'] ?? 0);
        }

        return StatusCounts::fromMap($counts);
    }

    public function completedRevenueByPeriod(
        BranchId $branchId,
        DateRange $range,
        Currency $currency,
        ReportPeriod $period,
    ): array {
        [$where, $params] = $this->completedInRange($branchId, $range);

        // The bucket is a leading substring of the stored `Y-m-d H:i:s` value:
        // ten characters for a day, seven for a month. SUBSTR is shared by both
        // engines; the bucket is therefore a UTC calendar key.
        $sql = sprintf(
            'SELECT SUBSTR(`scheduled_start`, 1, %%d) AS bucket, COUNT(*) AS c, '
            . 'COALESCE(SUM(`total_minor_units`), 0) AS s FROM %s WHERE %s '
            . 'GROUP BY bucket ORDER BY bucket ASC',
            $this->quotedTable(),
            $where
        );

        $prepared = $this->prepare($sql, [$period->bucketLength(), ...$params]);

        /** @var list<array<string, mixed>> $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $rows = $this->wpdb->get_results($prepared, ARRAY_A);

        $points = [];

        foreach ($rows as $row) {
            $points[] = new PeriodRevenue(
                bucket: (string) ($row['bucket'] ?? ''),
                completedCount: (int) ($row['c'] ?? 0),
                revenue: Money::fromMinorUnits((int) ($row['s'] ?? 0), $currency),
            );
        }

        return $points;
    }

    public function topServices(BranchId $branchId, DateRange $range, Currency $currency, int $limit): array
    {
        // Two tables: the line rows carry the money and the service id, the parent
        // carries the status and the time. So the completed-and-in-range filter is
        // on the parent, joined in. Branch is filtered on the parent too, which is
        // authoritative; the child's own branch_id is denormalised but not relied
        // on here.
        $sql = sprintf(
            'SELECT bi.`service_id` AS service_id, MAX(bi.`name_snapshot`) AS name, '
            . 'COUNT(DISTINCT bi.`booking_id`) AS bookings, '
            . 'COALESCE(SUM(bi.`quantity`), 0) AS quantity, '
            . 'COALESCE(SUM(bi.`unit_price_minor` * bi.`quantity`), 0) AS revenue '
            . 'FROM %s bi INNER JOIN %s b ON b.`id` = bi.`booking_id` '
            . 'WHERE b.`branch_id` = %%d AND b.`status` = %%s '
            . 'AND b.`scheduled_start` >= %%s AND b.`scheduled_start` < %%s '
            . 'GROUP BY bi.`service_id` ORDER BY revenue DESC, bi.`service_id` ASC LIMIT %%d',
            $this->quotedLinesTable(),
            $this->quotedTable()
        );

        $prepared = $this->prepare($sql, [
            $branchId->toInt(),
            BookingStatus::Completed->value,
            ...$this->rangeParams($range),
            $this->boundedLimit($limit),
        ]);

        /** @var list<array<string, mixed>> $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $rows = $this->wpdb->get_results($prepared, ARRAY_A);

        $services = [];

        foreach ($rows as $row) {
            $services[] = new ServiceRevenue(
                serviceId: (int) ($row['service_id'] ?? 0),
                name: (string) ($row['name'] ?? ''),
                bookings: (int) ($row['bookings'] ?? 0),
                quantity: (int) ($row['quantity'] ?? 0),
                revenue: Money::fromMinorUnits((int) ($row['revenue'] ?? 0), $currency),
            );
        }

        return $services;
    }

    public function topCustomers(BranchId $branchId, DateRange $range, Currency $currency, int $limit): array
    {
        [$where, $params] = $this->completedInRange($branchId, $range);

        $sql = sprintf(
            'SELECT `customer_id` AS customer_id, COUNT(*) AS bookings, '
            . 'COALESCE(SUM(`total_minor_units`), 0) AS revenue FROM %s WHERE %s '
            . 'GROUP BY `customer_id` ORDER BY revenue DESC, `customer_id` ASC LIMIT %%d',
            $this->quotedTable(),
            $where
        );

        $prepared = $this->prepare($sql, [...$params, $this->boundedLimit($limit)]);

        /** @var list<array<string, mixed>> $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $rows = $this->wpdb->get_results($prepared, ARRAY_A);

        $customers = [];

        foreach ($rows as $row) {
            $customers[] = new CustomerRevenue(
                customerId: (int) ($row['customer_id'] ?? 0),
                bookings: (int) ($row['bookings'] ?? 0),
                revenue: Money::fromMinorUnits((int) ($row['revenue'] ?? 0), $currency),
            );
        }

        return $customers;
    }

    public function customerLifetimeStats(BranchId $branchId, array $customerIds, Currency $currency): array
    {
        $ids = array_values(array_unique(array_map('intval', $customerIds)));

        if ([] === $ids) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));

        [$where, $params] = $this->scopedWhere(
            ['`status` = %s', sprintf('`customer_id` IN (%s)', $placeholders)],
            [BookingStatus::Completed->value, ...$ids],
            $branchId
        );

        $sql = sprintf(
            'SELECT `customer_id` AS customer_id, COUNT(*) AS visits, '
            . 'COALESCE(SUM(`total_minor_units`), 0) AS spent, '
            . 'MAX(`scheduled_start`) AS last_visit '
            . 'FROM %s WHERE %s GROUP BY `customer_id`',
            $this->quotedTable(),
            $where
        );

        $prepared = $this->prepare($sql, $params);

        /** @var list<array<string, mixed>> $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $rows = $this->wpdb->get_results($prepared, ARRAY_A);

        $stats = [];

        foreach ($rows as $row) {
            $id = (int) ($row['customer_id'] ?? 0);

            $stats[$id] = new CustomerLifetimeStats(
                customerId: $id,
                visits: (int) ($row['visits'] ?? 0),
                spent: Money::fromMinorUnits((int) ($row['spent'] ?? 0), $currency),
                lastVisitAt: $this->parseStoredDateTime($row['last_visit'] ?? null),
            );
        }

        return $stats;
    }

    public function returningCustomerRate(BranchId $branchId): int
    {
        // One pass over the branch's completed bookings, grouped per customer, then
        // aggregated: `served` is how many distinct customers have ever completed a
        // wash, `returning` how many did so more than once. COUNT / SUM(CASE ...)
        // over a derived table is shared by MySQL and SQLite, so the integration
        // suite exercises the real SQL.
        [$where, $params] = $this->scopedWhere(
            ['`status` = %s'],
            [BookingStatus::Completed->value],
            $branchId
        );

        // `returners` rather than `returning`: RETURNING is a reserved keyword in
        // both SQLite and MySQL 8, and using it as a column alias mis-parses.
        $sql = sprintf(
            'SELECT COUNT(*) AS served, '
            . 'COALESCE(SUM(CASE WHEN visits > 1 THEN 1 ELSE 0 END), 0) AS returners FROM ('
            . 'SELECT `customer_id`, COUNT(*) AS visits FROM %s WHERE %s GROUP BY `customer_id`'
            . ') t',
            $this->quotedTable(),
            $where
        );

        /** @var array<string, mixed>|null $row */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $row = $this->wpdb->get_row($this->prepare($sql, $params), ARRAY_A);

        $served = (int) ($row['served'] ?? 0);
        if (0 === $served) {
            return 0;
        }

        return (int) round((int) ($row['returners'] ?? 0) / $served * 100);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * The WHERE for "Completed bookings of this branch, in this range" — the
     * filter every revenue figure shares.
     *
     * @return array{0: string, 1: list<scalar>}
     */
    private function completedInRange(BranchId $branchId, DateRange $range): array
    {
        return $this->scopedWhere(
            ['`status` = %s', '`scheduled_start` >= %s', '`scheduled_start` < %s'],
            [BookingStatus::Completed->value, ...$this->rangeParams($range)],
            $branchId
        );
    }

    /**
     * The range bounds as the stored datetime strings.
     *
     * @return list<string>
     */
    private function rangeParams(DateRange $range): array
    {
        return [
            $range->start->format(self::DATETIME_FORMAT),
            $range->end->format(self::DATETIME_FORMAT),
        ];
    }

    /**
     * Parses a stored `Y-m-d H:i:s` datetime (UTC) into an immutable instant, or
     * null when the value is missing — MAX() over an empty group yields null.
     */
    private function parseStoredDateTime(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || '' === $value) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat(
            self::DATETIME_FORMAT,
            $value,
            new DateTimeZone('UTC')
        );

        return false === $parsed ? null : $parsed;
    }

    /**
     * A sane, positive row cap. A non-positive limit would be a caller error that
     * MySQL and SQLite disagree about (one rejects a negative LIMIT, the other
     * treats it as unbounded), so it is clamped to at least one here rather than
     * left to differ by engine.
     */
    private function boundedLimit(int $limit): int
    {
        return max(1, $limit);
    }

    /**
     * Backtick-quoted booking-items table, mirroring the base class's own
     * quotedTable() for the one query that reaches a second table.
     */
    private function quotedLinesTable(): string
    {
        return '`' . str_replace('`', '', Tables::bookingItems()) . '`';
    }
}
