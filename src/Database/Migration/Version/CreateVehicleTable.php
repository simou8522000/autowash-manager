<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.3.0 — the vehicles table.
 *
 * Notes worth keeping:
 *
 * There is deliberately NO UNIQUE constraint on the plate (approved decision).
 * Enforcing "no two active vehicles share a plate" as a database UNIQUE would
 * collide with legitimate plate re-use over time — a sold car keeps its old,
 * now-inactive record, and MySQL has no partial unique index to scope
 * uniqueness to active rows. The rule is enforced in the application layer
 * instead. `plate_comparable` is indexed for fast lookup, not for uniqueness.
 *
 * The name is stored across `plate_display` (what the operator typed) and
 * `plate_comparable` (normalised, indexed, matched on) — the same denormalised
 * pair Customer used for display_name, driven by the existing PlateNumber value
 * object.
 *
 * `branch_id` is denormalised onto the row (= the owning customer's branch) so
 * that branch-scoped queries can use a composite index without joining through
 * the customer (ADR-008).
 *
 * `vin` is a nullable column with no value object yet (approved). `type` is a
 * required enum with a sane default. make / model / color are nullable strings.
 * Timestamps are DATETIME (not TIMESTAMP) and always UTC.
 *
 * No booking data lives here; bookings will reference this table's id.
 */
final class CreateVehicleTable extends AbstractMigration
{
    public static function version(): string
    {
        return '1.3.0';
    }

    public function description(): string
    {
        return 'Create the vehicles table.';
    }

    public function up(): void
    {
        $this->createTable(
            Tables::vehicles(),
            "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            branch_id BIGINT UNSIGNED NOT NULL,
            customer_id BIGINT UNSIGNED NOT NULL,
            plate_display VARCHAR(20) NOT NULL DEFAULT '',
            plate_comparable VARCHAR(20) NOT NULL DEFAULT '',
            type VARCHAR(20) NOT NULL DEFAULT 'car',
            vin VARCHAR(17) NULL DEFAULT NULL,
            make VARCHAR(60) NULL DEFAULT NULL,
            model VARCHAR(60) NULL DEFAULT NULL,
            model_year SMALLINT UNSIGNED NULL DEFAULT NULL,
            color VARCHAR(40) NULL DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            notes TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY idx_branch_plate (branch_id, plate_comparable),
            KEY idx_customer (customer_id),
            KEY idx_branch_status (branch_id, status),
            KEY idx_branch_vin (branch_id, vin)
            "
        );
    }
}
