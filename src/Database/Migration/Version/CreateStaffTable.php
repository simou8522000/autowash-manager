<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.6.0 — the staff table (the branch roster).
 *
 * Column and index notes worth keeping:
 *
 * THERE IS DELIBERATELY NO UNIQUE CONSTRAINT ON THE NAME. Unlike the customer
 * phone, and unlike the service name rule enforced in the application layer,
 * staff names carry no uniqueness rule at all: two employees called John Smith is
 * ordinary, and a system that refused the second would be wrong about the world.
 * There is nothing here for the engine to enforce and nothing for the application
 * to check.
 *
 * `phone` IS NULLABLE, WHICH THE CUSTOMER EQUIVALENT IS NOT. A branch may
 * genuinely not hold a number for someone, so an absent number is stored as NULL
 * rather than an empty string — that distinction is what lets StaffMapper read it
 * back as null instead of an empty PhoneNumber. It is stored in E.164 form, the
 * same canonical representation the customers table uses, so VARCHAR(20) matches.
 *
 * `phone` IS NOT INDEXED. Customer indexes its phone because CustomerRepository
 * looks customers up by it; StaffRepository has no such query, so an index here
 * would cost write amplification to serve nothing. It can be added later without
 * a data migration if a lookup ever appears.
 *
 * `full_name` is VARCHAR(150) to match Staff::MAX_NAME_LENGTH exactly, so the
 * aggregate can never produce a value the column would truncate.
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
 *
 * The table holds roster membership and nothing else. Shifts, working hours,
 * leave, skills, permissions, payroll and WordPress user accounts belong to later
 * modules and must not be retrofitted onto these columns.
 */
final class CreateStaffTable extends AbstractMigration
{
    public static function version(): string
    {
        return '1.6.0';
    }

    public function description(): string
    {
        return 'Create the staff table.';
    }

    /**
     * Indexes are chosen from the queries WpdbStaffRepository actually issues,
     * and no others. A branch roster is a very small table — a handful of rows,
     * rarely more than a few dozen — so every speculative index would cost write
     * amplification and storage to save a scan that was never expensive.
     *
     *   PRIMARY (id)
     *     find() and get(), which are unscoped lookups by surrogate key.
     *
     *   idx_branch_status_order (branch_id, status, display_order)
     *     findActive() — equality on branch_id and status, then display_order
     *     usable for the ORDER BY. The same index serves countActive(), and
     *     serves countAll() and findAll()'s branch filter through its leftmost
     *     column.
     *
     * DELIBERATELY OMITTED:
     *
     *   - A separate (branch_id, display_order) for findAll(). That is the admin
     *     roster screen, run rarely and by one operator; the index above already
     *     covers its branch filter, and only the ordering falls back to a
     *     filesort over a single branch's handful of rows.
     *   - Anything on full_name. Nothing queries by name — there is no uniqueness
     *     rule and no name lookup — and it appears only as an ORDER BY tiebreak.
     *   - Anything on phone. StaffRepository has no phone lookup, unlike
     *     CustomerRepository.
     */
    public function up(): void
    {
        $this->createTable(
            Tables::staff(),
            "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            branch_id BIGINT UNSIGNED NOT NULL,
            full_name VARCHAR(150) NOT NULL DEFAULT '',
            phone VARCHAR(20) NULL DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            display_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY idx_branch_status_order (branch_id, status, display_order)
            "
        );
    }
}
