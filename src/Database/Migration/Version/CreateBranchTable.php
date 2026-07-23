<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.1.0 — the branches table.
 *
 * Column notes worth keeping:
 *
 * `slug` is UNIQUE at the database level, not merely checked in the repository.
 * The application check produces a good error message; the index is what
 * actually prevents two concurrent requests both passing that check and both
 * inserting.
 *
 * `operating_hours` is LONGTEXT holding JSON rather than fourteen time columns.
 * This is a deliberate, approved exception to ADR-001's preference for real
 * columns, and the justification is that the value is never used in a WHERE
 * clause: we never ask "which branches open before 08:00", only "is THIS branch
 * open at THIS time", always after the branch is loaded. A value never queried
 * across rows gains nothing from being a column, and a fixed column layout
 * would make split shifts impossible without a schema change.
 *
 * LONGTEXT rather than the native JSON type because MariaDB and older MySQL
 * differ in their support, and we validate the structure in PHP anyway.
 *
 * `currency` is CHAR(3), holding the ISO 4217 code. Amounts elsewhere are bare
 * minor-unit integers, so this column is what gives them meaning.
 *
 * `is_default` is TINYINT with a plain index rather than a partial unique
 * index, because MySQL has no partial indexes. Exactly one row should carry 1;
 * that invariant is enforced by the seeder and by the application, and is
 * documented here so the absence of a constraint reads as a known limitation
 * rather than an oversight.
 *
 * Timestamps are DATETIME, not TIMESTAMP. TIMESTAMP is silently converted by
 * MySQL between the session timezone and UTC, which would corrupt values on a
 * server whose timezone is not UTC. DATETIME stores exactly what it is given,
 * and we always give it UTC (ARCHITECTURE.md §10.5).
 */
final class CreateBranchTable extends AbstractMigration
{
    public static function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Create the branches table.';
    }

    public function up(): void
    {
        $this->createTable(
            Tables::branches(),
            "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            slug VARCHAR(60) NOT NULL DEFAULT '',
            name VARCHAR(150) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            timezone VARCHAR(64) NOT NULL DEFAULT 'UTC',
            currency CHAR(3) NOT NULL DEFAULT 'USD',
            operating_hours LONGTEXT NULL,
            phone VARCHAR(20) NULL DEFAULT NULL,
            email VARCHAR(254) NULL DEFAULT NULL,
            address_line_1 VARCHAR(191) NULL DEFAULT NULL,
            address_line_2 VARCHAR(191) NULL DEFAULT NULL,
            city VARCHAR(100) NULL DEFAULT NULL,
            country_code CHAR(2) NULL DEFAULT NULL,
            is_default TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY idx_slug (slug),
            KEY idx_status_name (status, name),
            KEY idx_is_default (is_default)
            "
        );
    }
}
