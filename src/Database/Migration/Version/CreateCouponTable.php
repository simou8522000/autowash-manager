<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.12.0 — the coupons table (a branch's discount codes).
 *
 * NO UNIQUE CONSTRAINT ON THE CODE, for the same reason as service and bay names:
 * the rule is "no two ACTIVE coupons at a branch share a code", which a plain
 * UNIQUE cannot express and which would block reusing a code for a new campaign
 * after the old one is withdrawn. The rule is enforced in the application layer;
 * `idx_branch_code` exists for the case-insensitive lookup on `code_comparable`.
 *
 * THE DISCOUNT IS A TYPE PLUS AN INTEGER VALUE — a percentage (1..100) or a fixed
 * amount in the branch currency's minor units. No FLOAT; the fixed-amount
 * currency is the branch's, so none is stored per row.
 *
 * VALIDITY IS TWO NULLABLE DATETIMES. Either bound may be open; whether a coupon
 * is "expired" is derived from them against the clock, never stored as a flag.
 *
 * `times_used` is a monotonic counter. `branch_id` is a logical relationship, not
 * a declared FOREIGN KEY. Timestamps are DATETIME and UTC.
 *
 * FORWARD-ONLY (ADR-004): no down(); a correction is a new migration.
 */
final class CreateCouponTable extends AbstractMigration
{
    /**
     * Held as a constant so the schema can be asserted against the mapper in a
     * test, mirroring CreateWashBayTable. dbDelta is whitespace-sensitive and
     * requires two spaces after PRIMARY KEY.
     */
    public const TABLE_BODY = "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            branch_id BIGINT UNSIGNED NOT NULL,
            code VARCHAR(40) NOT NULL DEFAULT '',
            code_comparable VARCHAR(40) NOT NULL DEFAULT '',
            discount_type VARCHAR(20) NOT NULL DEFAULT 'fixed',
            discount_value BIGINT UNSIGNED NOT NULL DEFAULT 0,
            starts_at DATETIME NULL DEFAULT NULL,
            ends_at DATETIME NULL DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            times_used INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY idx_branch_code (branch_id, code_comparable),
            KEY idx_branch_status (branch_id, status)
            ";

    public static function version(): string
    {
        return '1.12.0';
    }

    public function description(): string
    {
        return 'Create the coupons table.';
    }

    /**
     * Indexes match the queries WpdbCouponRepository issues:
     *
     *   PRIMARY (id)                         find()/get(), unscoped by surrogate key.
     *   idx_branch_code                      findByCode() and activeCodeExists(),
     *     (branch_id, code_comparable)       run on redemption and on every create.
     *   idx_branch_status (branch_id,        the branch filter for findAll(); the
     *     status)                            status column also serves the active check.
     */
    public function up(): void
    {
        $this->createTable(Tables::coupons(), self::TABLE_BODY);
    }
}
