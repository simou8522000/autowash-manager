<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.7.0 — the wash bays table (a branch's physical capacity).
 *
 * Column and index notes worth keeping:
 *
 * THERE IS DELIBERATELY NO UNIQUE CONSTRAINT ON THE NAME. The rule is "no two
 * ACTIVE bays at a branch share a label", and MySQL has no partial index to scope
 * uniqueness to active rows. A plain `UNIQUE (branch_id, name)` would permanently
 * block the legitimate decommission-and-rebuild cycle: a retired "Bay 2" would
 * forbid a new one forever. Worse, `UNIQUE (branch_id, name, status)` — the
 * workaround that looks correct — would reject two INACTIVE bays sharing a label,
 * which is legitimate data whenever a label has been recycled twice, and it would
 * fail during a routine decommissioning. The rule is enforced in the application
 * layer instead, and `idx_branch_name` exists for fast lookup, not for
 * uniqueness. Same decision, same reasoning, as the service name and the vehicle
 * plate.
 *
 * `name` is VARCHAR(100) to match WashBay::MAX_NAME_LENGTH exactly, so the
 * aggregate can never produce a value the column would truncate. It is shorter
 * than the 150 that services and staff allow because a bay label is a physical
 * marker — "Bay 3", "Tunnel" — not prose.
 *
 * `display_order` IS NOT UNIQUE, DELIBERATELY. Ties are ordinary while an
 * operator is rearranging a list, and forcing uniqueness would turn every reorder
 * into a cascading renumber. Deterministic ordering is provided by the
 * repository's `display_order, name, id` sort, not by a constraint here.
 *
 * THE TABLE HOLDS CAPACITY MEMBERSHIP AND NOTHING ELSE. There is no occupancy
 * column, no current booking, no maintenance window, no capacity number. Occupancy
 * is derived from bookings over a time range and storing it here would create a
 * second source of truth that goes wrong the first time a booking is moved. A bay
 * holds one vehicle; a structure holding three is three bays. Availability windows
 * belong to a later module, where a date range is a first-class concept. None of
 * these may be retrofitted onto these columns.
 *
 * `branch_id` is a logical relationship, not a declared FOREIGN KEY, consistent
 * with every other table in this project. Hosts vary in engine and collation, and
 * a declared constraint can make an otherwise routine upgrade fail on someone
 * else's server. WordPress core declares none either.
 *
 * Timestamps are DATETIME, not TIMESTAMP, and always UTC — TIMESTAMP is silently
 * converted by MySQL against the session timezone, which corrupts values on a
 * server that is not UTC. There is no money on this table, so no FLOAT question
 * arises; had there been, it would be integer minor units (§10.5).
 *
 * FORWARD-ONLY. There is no down() and no rollback: MigrationInterface does not
 * declare one, deliberately (ADR-004). Correcting a shipped migration means
 * writing a new one, never editing this file.
 */
final class CreateWashBayTable extends AbstractMigration
{
    /**
     * The table body handed to dbDelta().
     *
     * Held as a constant rather than inlined into up() — the one place this file
     * departs from CreateServiceTable and CreateStaffTable. The reason is
     * testability: dbDelta() and a WordPress install are unavailable in the test
     * harness, so up() cannot be executed there, and a schema that no test can
     * read is a schema that can silently drift from the mapper and repository it
     * has to match. Exposing the definition lets that agreement be asserted. It
     * changes no behaviour; up() passes exactly this string.
     *
     * dbDelta is whitespace-sensitive and requires two spaces after PRIMARY KEY.
     */
    public const TABLE_BODY = "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            branch_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(100) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            display_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY idx_branch_status_order (branch_id, status, display_order),
            KEY idx_branch_name (branch_id, name)
            ";

    public static function version(): string
    {
        return '1.7.0';
    }

    public function description(): string
    {
        return 'Create the wash bays table.';
    }

    /**
     * Indexes are chosen from the queries WpdbWashBayRepository actually issues,
     * and no others. A branch has a handful of bays — single digits, rarely more
     * than a dozen — so every speculative index would cost write amplification and
     * storage to save a scan that was never expensive.
     *
     *   PRIMARY (id)
     *     find() and get(), which are unscoped lookups by surrogate key.
     *
     *   idx_branch_status_order (branch_id, status, display_order)
     *     findActive() — the branch's usable capacity in display order. Equality
     *     on branch_id and status, then display_order usable for the ORDER BY. The
     *     same index serves countActive(), and serves countAll() and findAll()'s
     *     branch filter through its leftmost column.
     *
     *   idx_branch_name (branch_id, name)
     *     activeNameExists(), which runs on every create, every rename and every
     *     reactivation. Without it that check scans every bay at the branch on a
     *     write path.
     *
     * DELIBERATELY OMITTED:
     *
     *   - A separate (branch_id, display_order) for findAll(). That is the admin
     *     list screen, run rarely and by one operator; the index above already
     *     covers its branch filter, and only the ordering falls back to a filesort
     *     over a single branch's handful of rows.
     *   - Anything on status alone or display_order alone. Neither is ever queried
     *     without a branch, so an index on either would never be chosen.
     *   - Anything on created_at or updated_at. Nothing sorts or filters by them.
     */
    public function up(): void
    {
        $this->createTable(Tables::washBays(), self::TABLE_BODY);
    }
}
