<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.5.0 — the services table (the branch catalogue).
 *
 * Column and index notes worth keeping:
 *
 * THERE IS DELIBERATELY NO UNIQUE CONSTRAINT ON THE NAME. The rule is "no two
 * ACTIVE services at a branch share a name", and MySQL has no partial index to
 * scope uniqueness to active rows. A plain `UNIQUE (branch_id, name)` would
 * permanently block the legitimate retire-and-recreate cycle: a deactivated
 * "Exterior Wash" would forbid a new one forever. The rule is enforced in the
 * application layer instead, and `idx_branch_name` exists for fast lookup, not
 * for uniqueness. This is the same decision, for the same reason, as the vehicle
 * plate (see CreateVehicleTable).
 *
 * MONEY IS INTEGER MINOR UNITS (§10.5). `price_minor` is BIGINT — never DECIMAL,
 * never FLOAT — with `currency` beside it so a stored amount is self-describing.
 * A bare integer with the currency held elsewhere is how 1000 JPY gets misread as
 * 10.00, because the exponent belongs to the currency, not to an assumption.
 *
 * `is_public` IS NOT A SECOND STATUS. `status` answers "may this be booked at
 * all?"; `is_public` answers "by whom?". An internal service — a warranty
 * rewash, a staff vehicle — is active and bookable by staff while never
 * appearing on a customer-facing form. Collapsing the two would force retiring a
 * service in order to hide it. It defaults to 1 because the common case is a
 * service customers may choose.
 *
 * `name` is VARCHAR(150) to match Service::MAX_NAME_LENGTH exactly, which in turn
 * matches BookingLine's name snapshot — so a service name can never be truncated
 * on its way into a booking line.
 *
 * `branch_id` is a logical relationship, not a declared FOREIGN KEY, consistent
 * with every other table in this project. Hosts vary in engine and collation, and
 * a declared constraint can make an otherwise routine upgrade fail on someone
 * else's server. WordPress core declares none either.
 *
 * Timestamps are DATETIME, not TIMESTAMP, and always UTC — TIMESTAMP is silently
 * converted by MySQL against the session timezone, which corrupts values on a
 * server that is not UTC.
 *
 * FORWARD-ONLY. There is no down() and no rollback: MigrationInterface does not
 * declare one, deliberately (ADR-004). Correcting a shipped migration means
 * writing a new one, never editing this file.
 *
 * No booking or pricing-history data lives here. Booking lines snapshot a
 * service's name, price and duration at the moment a booking is made, so editing
 * a service never rewrites what a customer already agreed to.
 */
final class CreateServiceTable extends AbstractMigration
{
    public static function version(): string
    {
        return '1.5.0';
    }

    public function description(): string
    {
        return 'Create the services table.';
    }

    /**
     * Indexes are chosen from the queries WpdbServiceRepository actually issues,
     * and no others. A branch catalogue is a small table — tens of rows, not
     * millions — so every speculative index would cost write amplification and
     * storage to save a scan that was never expensive.
     *
     *   PRIMARY (id)
     *     find(), get(), and the `id IN (...)` of findManyByIds().
     *
     *   idx_branch_status_order (branch_id, status, display_order)
     *     findActive() — the booking form's list, and the hottest read in the
     *     module. Equality on branch_id and status, then display_order usable for
     *     the ORDER BY. Also serves countActive(), and countAll() and findAll()'s
     *     branch filter through the leftmost column.
     *
     *   idx_branch_name (branch_id, name)
     *     activeNameExists(), which runs on every create and every rename. Without
     *     it that check scans every service at the branch on a write path.
     *
     * DELIBERATELY OMITTED: a separate (branch_id, display_order) for findAll().
     * findAll() is the admin list screen, run rarely and by one operator, and the
     * index above already indexes its branch filter; only the ordering falls back
     * to a filesort over a single branch's rows. That is not worth a third index
     * on a table this size.
     */
    public function up(): void
    {
        $this->createTable(
            Tables::services(),
            "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            branch_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(150) NOT NULL DEFAULT '',
            description TEXT NULL,
            price_minor BIGINT NOT NULL DEFAULT 0,
            currency CHAR(3) NOT NULL DEFAULT 'USD',
            duration_minutes INT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            is_public TINYINT(1) NOT NULL DEFAULT 1,
            display_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY idx_branch_status_order (branch_id, status, display_order),
            KEY idx_branch_name (branch_id, name)
            "
        );
    }
}
