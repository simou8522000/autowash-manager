<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.11.0 — the loyalty accounts table (a customer's points balance at
 * a branch).
 *
 * POINTS ARE AN INTEGER COUNT, NOT MONEY. `points` is a whole, UNSIGNED balance;
 * there is no currency and no FLOAT. The aggregate refuses to overdraw it, which
 * is why UNSIGNED is safe.
 *
 * ONE ACCOUNT PER CUSTOMER is enforced in the application layer (findByCustomer
 * before opening), not by a database UNIQUE, so the conflict surfaces as a clear
 * domain error rather than a write failure and cannot fail a migration on
 * pre-existing duplicate data. `idx_branch_customer` exists for that lookup, and
 * `idx_branch_points` for the members-by-balance list — neither is UNIQUE.
 *
 * `branch_id` and `customer_id` are logical relationships, not declared FOREIGN
 * KEYs, consistent with every table here. Timestamps are DATETIME and UTC.
 *
 * FORWARD-ONLY (ADR-004): no down(); a correction is a new migration.
 */
final class CreateLoyaltyTable extends AbstractMigration
{
    /**
     * Held as a constant so the schema can be asserted against the mapper in a
     * test, mirroring CreateWashBayTable. dbDelta is whitespace-sensitive and
     * requires two spaces after PRIMARY KEY.
     */
    public const TABLE_BODY = "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            branch_id BIGINT UNSIGNED NOT NULL,
            customer_id BIGINT UNSIGNED NOT NULL,
            points INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY idx_branch_customer (branch_id, customer_id),
            KEY idx_branch_points (branch_id, points)
            ";

    public static function version(): string
    {
        return '1.11.0';
    }

    public function description(): string
    {
        return 'Create the loyalty accounts table.';
    }

    /**
     * Indexes match the queries WpdbLoyaltyAccountRepository issues:
     *
     *   PRIMARY (id)                       find()/get(), unscoped by surrogate key.
     *   idx_branch_customer                findByCustomer() — the one-account rule
     *     (branch_id, customer_id)         check, run before every open.
     *   idx_branch_points (branch_id,      findAll() — the members list, ordered
     *     points)                          by points within a branch.
     */
    public function up(): void
    {
        $this->createTable(Tables::loyaltyAccounts(), self::TABLE_BODY);
    }
}
