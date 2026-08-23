<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.10.0 — the inventory table (a branch's consumables and their
 * stock levels).
 *
 * NO UNIQUE CONSTRAINT ON THE NAME, for the same reason as wash bays and
 * services: the rule is "no two ACTIVE items at a branch share a name", which no
 * plain UNIQUE can express, and a UNIQUE would block the legitimate
 * discontinue-and-replace cycle. The rule is enforced in the application layer;
 * `idx_branch_name` exists for fast lookup on that write-path check, not for
 * uniqueness. `name_comparable` holds the normalised form the check matches on.
 *
 * QUANTITIES ARE INTEGER COUNTS, NOT MONEY. `stock` and `minimum` are whole units
 * in the item's own `unit`; there is no currency and no FLOAT. Fractional stock
 * is a different model (a smaller base unit) and is deliberately not faked here.
 * They are UNSIGNED because the aggregate refuses to drive stock below zero.
 *
 * NO "low stock" COLUMN. Whether an item is low is stock ≤ minimum, derived at
 * read time; storing it would be a second source of truth that goes wrong the
 * first time a quantity moves.
 *
 * `branch_id` is a logical relationship, not a declared FOREIGN KEY, consistent
 * with every table here. Timestamps are DATETIME and always UTC.
 *
 * FORWARD-ONLY (ADR-004): no down(); a correction is a new migration.
 */
final class CreateInventoryTable extends AbstractMigration
{
    /**
     * Held as a constant so the schema can be asserted against the mapper in a
     * test, mirroring CreateWashBayTable. dbDelta is whitespace-sensitive and
     * requires two spaces after PRIMARY KEY.
     */
    public const TABLE_BODY = "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            branch_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(150) NOT NULL DEFAULT '',
            name_comparable VARCHAR(150) NOT NULL DEFAULT '',
            unit VARCHAR(20) NOT NULL DEFAULT '',
            stock INT UNSIGNED NOT NULL DEFAULT 0,
            minimum INT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            display_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY idx_branch_status_order (branch_id, status, display_order),
            KEY idx_branch_name (branch_id, name_comparable)
            ";

    public static function version(): string
    {
        return '1.10.0';
    }

    public function description(): string
    {
        return 'Create the inventory table.';
    }

    /**
     * Indexes match the queries WpdbInventoryItemRepository issues:
     *
     *   PRIMARY (id)                          find()/get(), unscoped by surrogate key.
     *   idx_branch_status_order               findActive()/countActive(), and via
     *     (branch_id, status, display_order)  its leftmost column findAll()/countAll().
     *   idx_branch_name                       activeNameExists(), run on every
     *     (branch_id, name_comparable)        create and rename.
     */
    public function up(): void
    {
        $this->createTable(Tables::inventory(), self::TABLE_BODY);
    }
}
