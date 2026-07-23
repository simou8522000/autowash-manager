<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.4.0 — the bookings and booking_items tables.
 *
 * TWO TABLES, ONE AGGREGATE. A booking is never read or written without its
 * lines, so both tables arrive in a single migration. Splitting them across two
 * versions would allow an install to exist, however briefly, with a bookings
 * table and nowhere to put its lines.
 *
 * RELATIONSHIPS ARE LOGICAL, NOT DECLARED. Like every other table in this
 * project, `customer_id`, `vehicle_id`, `branch_id` and `booking_id` are indexed
 * columns rather than declared FOREIGN KEYs. This matches the existing
 * migrations and is deliberate for a distributed WordPress product: hosts vary
 * in engine and collation, a declared constraint can make an otherwise routine
 * upgrade fail on someone else's server, and WordPress core itself declares none.
 * Referential integrity is enforced by the application layer, which is also where
 * the rules actually live (a vehicle must belong to the booking's customer — a
 * constraint no FK could express anyway).
 *
 * BRANCH SCOPING (ADR-008). Both tables carry `branch_id`, including the lines
 * table, which could otherwise reach the branch through its parent. The
 * denormalisation is what lets a branch-scoped query on lines use a composite
 * index without a join, and it keeps the "every business table is branch-scoped"
 * rule literal rather than mostly-true.
 *
 * MONEY IS INTEGER MINOR UNITS (§10.5). `total_minor_units` and
 * `unit_price_minor` are BIGINT, never DECIMAL and never FLOAT. Each row carries
 * its own `currency`, so a stored amount is always self-describing — a bare
 * integer with the currency held elsewhere is how amounts get misread by a
 * factor of 100 for zero-decimal currencies such as JPY.
 *
 * DERIVED COLUMNS EARN THEIR PLACE. `scheduled_end`, `duration_minutes`,
 * `total_minor_units` and `currency` on the parent row are all recomputable from
 * the lines, and the aggregate does recompute them on load. They exist as columns
 * because the calendar, the list screens and reporting filter and sum on them
 * across rows — which is precisely the test ADR-001 sets for a column, and the
 * opposite of the ADR-019 schedule blob that is never queried across rows.
 *
 * TIMESTAMPS ARE DATETIME, NOT TIMESTAMP, and always UTC — the same reasoning as
 * every preceding migration: TIMESTAMP is silently converted by MySQL against the
 * session timezone, which corrupts values on a server that is not UTC.
 *
 * No payment data lives here. Payments are a separate module and will reference
 * this table's id.
 */
final class CreateBookingTables extends AbstractMigration
{
    public static function version(): string
    {
        return '1.4.0';
    }

    public function description(): string
    {
        return 'Create the bookings and booking items tables.';
    }

    public function up(): void
    {
        $this->createBookingsTable();
        $this->createBookingItemsTable();
    }

    /**
     * The booking aggregate root.
     *
     * `UNIQUE (branch_id, reference)` is the reference identity rule enforced at
     * the engine level. References are unique WITHIN a branch, not globally —
     * each branch numbers its own bookings, matching how every other business key
     * in this project is scoped. The generator probes for a free number first for
     * a clean result, but this index is what actually prevents the race between
     * two concurrent inserts settling on the same number.
     *
     * `idx_branch_status_start` is the index behind the defining query of the
     * product (ADR-001): "all bookings for branch X, with status Y, scheduled
     * between two dates, ordered by time". Column order matters — branch and
     * status are equality predicates, the timestamp is the range, and a range
     * column must come last to be usable.
     *
     * `idx_branch_start` exists alongside it because the calendar also asks the
     * same question WITHOUT a status filter, and the composite above cannot serve
     * a range on `scheduled_start` when `status` is not constrained.
     */
    private function createBookingsTable(): void
    {
        $this->createTable(
            Tables::bookings(),
            "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            branch_id BIGINT UNSIGNED NOT NULL,
            customer_id BIGINT UNSIGNED NOT NULL,
            vehicle_id BIGINT UNSIGNED NOT NULL,
            reference VARCHAR(32) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'scheduled',
            scheduled_start DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            scheduled_end DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            duration_minutes INT UNSIGNED NOT NULL DEFAULT 0,
            total_minor_units BIGINT NOT NULL DEFAULT 0,
            currency CHAR(3) NOT NULL DEFAULT 'USD',
            notes TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY idx_branch_reference (branch_id, reference),
            KEY idx_branch_status_start (branch_id, status, scheduled_start),
            KEY idx_branch_start (branch_id, scheduled_start),
            KEY idx_branch_customer (branch_id, customer_id),
            KEY idx_branch_vehicle (branch_id, vehicle_id)
            "
        );
    }

    /**
     * The booking's child lines.
     *
     * `UNIQUE (booking_id, position)` is load-bearing rather than decorative. A
     * BookingLine deliberately has no identity of its own, so the repository
     * synchronises lines by POSITION — updating the row at each position,
     * inserting beyond the end, and deleting the surplus. This index is what makes
     * that key structurally sound: two rows can never claim the same slot in the
     * same booking, so the synchroniser can never silently duplicate a line.
     *
     * `service_id` is a soft reference to a catalogue that does not exist yet, so
     * it is an indexed column with no constraint and a zero default. The snapshot
     * columns beside it — `name_snapshot`, `unit_price_minor`, `duration_minutes`
     * — are what make a line self-contained: a later edit to the catalogue's price
     * or duration must never alter a booking already taken. That historical
     * accuracy is the entire reason snapshots exist, and it is why these are real
     * columns rather than a join.
     */
    private function createBookingItemsTable(): void
    {
        $this->createTable(
            Tables::bookingItems(),
            "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            booking_id BIGINT UNSIGNED NOT NULL,
            branch_id BIGINT UNSIGNED NOT NULL,
            position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            service_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            name_snapshot VARCHAR(150) NOT NULL DEFAULT '',
            unit_price_minor BIGINT NOT NULL DEFAULT 0,
            currency CHAR(3) NOT NULL DEFAULT 'USD',
            duration_minutes INT UNSIGNED NOT NULL DEFAULT 0,
            quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            PRIMARY KEY  (id),
            UNIQUE KEY idx_booking_position (booking_id, position),
            KEY idx_branch (branch_id),
            KEY idx_service (service_id)
            "
        );
    }
}
