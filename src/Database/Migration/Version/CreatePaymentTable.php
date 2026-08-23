<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.9.0 — the payments table (money taken at a branch).
 *
 * MONEY IS TWO INTEGER COLUMNS, NEVER A FLOAT (§10.5). `amount_minor_units` is a
 * signed BIGINT so a reversing (negative) correction entry is representable
 * without a second table, and `currency_code` travels with each payment so a row
 * reconciles correctly even if the branch's currency is later changed. There is
 * no FLOAT anywhere on this table.
 *
 * `booking_id` IS NULLABLE. A walk-in can pay for work that was never booked, so
 * the link is optional. It is a logical relationship, not a declared FOREIGN KEY
 * — consistent with every other table here, because a declared constraint can
 * make a routine upgrade fail on a host with a different engine or collation, and
 * WordPress core declares none either.
 *
 * NO status COLUMN. A payment is an immutable fact, not a lifecycle: there is no
 * active/inactive flag and no state machine, because a mistaken payment is
 * corrected by a reversing entry, never by editing the row. The table therefore
 * has nothing to toggle.
 *
 * Timestamps are DATETIME and always UTC — TIMESTAMP is silently converted by
 * MySQL against the session timezone, which corrupts values on a non-UTC server.
 * `paid_at` is separate from `created_at`: money can be recorded after the fact,
 * so when it was taken and when the row was written are different questions.
 *
 * FORWARD-ONLY. There is no down() and no rollback (ADR-004); correcting a
 * shipped migration means writing a new one, never editing this file.
 */
final class CreatePaymentTable extends AbstractMigration
{
    /**
     * The table body handed to dbDelta(). Held as a constant so the schema can be
     * asserted against the mapper in a test, mirroring CreateWashBayTable.
     *
     * dbDelta is whitespace-sensitive and requires two spaces after PRIMARY KEY.
     */
    public const TABLE_BODY = "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            branch_id BIGINT UNSIGNED NOT NULL,
            booking_id BIGINT UNSIGNED NULL DEFAULT NULL,
            amount_minor_units BIGINT NOT NULL DEFAULT 0,
            currency_code CHAR(3) NOT NULL DEFAULT '',
            method VARCHAR(20) NOT NULL DEFAULT 'cash',
            reference VARCHAR(100) NULL DEFAULT NULL,
            notes VARCHAR(500) NULL DEFAULT NULL,
            paid_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY idx_branch_paid (branch_id, paid_at),
            KEY idx_branch_method_paid (branch_id, method, paid_at),
            KEY idx_booking (booking_id)
            ";

    public static function version(): string
    {
        return '1.9.0';
    }

    public function description(): string
    {
        return 'Create the payments table.';
    }

    /**
     * Indexes are chosen from the queries WpdbPaymentRepository actually issues:
     *
     *   PRIMARY (id)                         find()/get(), unscoped by surrogate key.
     *   idx_branch_paid (branch_id, paid_at) findAll() — the invoices list, branch
     *                                        filter then paid_at for the ORDER BY.
     *   idx_branch_method_paid               methodTotals() — the money screen's
     *     (branch_id, method, paid_at)       grouped sum over a range.
     *   idx_booking (booking_id)             findForBooking().
     */
    public function up(): void
    {
        $this->createTable(Tables::payments(), self::TABLE_BODY);
    }
}
