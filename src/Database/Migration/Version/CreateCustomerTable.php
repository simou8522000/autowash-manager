<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.2.0 — the customers table.
 *
 * Column and index notes worth keeping:
 *
 * `UNIQUE (branch_id, phone)` is the customer identity rule, enforced at the
 * engine level. The phone is unique WITHIN a branch, not globally: the same
 * person may legitimately be a customer at two branches of a chain, and each
 * branch's records are its own. The application checks this first for a friendly
 * message, but the index is what actually prevents the race between two
 * concurrent inserts.
 *
 * The name is stored across `type`, `first_name`, `last_name`, `company_name`,
 * with `display_name` denormalised from whichever applies. display_name exists
 * as its own indexed column because it — unlike the schedule in ADR-019 — IS
 * queried across rows: the customer list sorts by it and search matches on it.
 * A value used in ORDER BY and WHERE earns a column.
 *
 * `marketing_consent` and `preferred_language` are present from day one, per the
 * approved design. Consent especially: it is a legal fact, and retrofitting a
 * consent column onto existing customers later is exactly the migration to
 * avoid. Tags are deliberately NOT here — when they arrive they will be a proper
 * many-to-many table, never a column or JSON.
 *
 * No vehicle data lives here. Vehicles are a separate aggregate that will
 * reference this table's id.
 *
 * Timestamps are DATETIME (not TIMESTAMP, which MySQL silently converts against
 * the session timezone) and always UTC.
 */
final class CreateCustomerTable extends AbstractMigration
{
    public static function version(): string
    {
        return '1.2.0';
    }

    public function description(): string
    {
        return 'Create the customers table.';
    }

    public function up(): void
    {
        $this->createTable(
            Tables::customers(),
            "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            branch_id BIGINT UNSIGNED NOT NULL,
            type VARCHAR(20) NOT NULL DEFAULT 'individual',
            display_name VARCHAR(191) NOT NULL DEFAULT '',
            first_name VARCHAR(100) NULL DEFAULT NULL,
            last_name VARCHAR(100) NULL DEFAULT NULL,
            company_name VARCHAR(191) NULL DEFAULT NULL,
            phone VARCHAR(20) NOT NULL DEFAULT '',
            email VARCHAR(254) NULL DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            notes TEXT NULL,
            marketing_consent TINYINT(1) NOT NULL DEFAULT 0,
            preferred_language VARCHAR(10) NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY idx_branch_phone (branch_id, phone),
            KEY idx_branch_status (branch_id, status),
            KEY idx_branch_name (branch_id, display_name),
            KEY idx_email (email)
            "
        );
    }
}
