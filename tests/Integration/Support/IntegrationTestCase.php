<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Support;

use PHPUnit\Framework\TestCase;

/**
 * Base class for integration tests that need a real database.
 *
 * Boots a fresh in-memory SQLite database per test, installs it as the global
 * $wpdb (which Tables reads for the prefix), and creates the schema with
 * portable DDL. "Fresh per test" is deliberate: shared state between tests is a
 * classic source of order-dependent failures.
 *
 * The DDL here is written for SQLite, not produced by the migration. The
 * migration's MySQL DDL is a separate concern verified against MySQL; these
 * tests verify repository BEHAVIOUR — that the real repository, mapper and
 * serializer collaborate correctly over real SQL. The two column layouts are
 * kept deliberately identical so the behaviour proven here transfers.
 */
abstract class IntegrationTestCase extends TestCase
{
    protected FakeWpdb $wpdb;

    protected function setUp(): void
    {
        require_once __DIR__ . '/wp-functions.php';

        $this->wpdb            = new FakeWpdb();
        $GLOBALS['wpdb']       = $this->wpdb;
        $GLOBALS['awm_test_options']   = [];
        $GLOBALS['awm_test_timezone']  = 'UTC';
        $GLOBALS['awm_test_blogname']  = 'Test Wash';

        $this->createBranchesTable();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
    }

    /**
     * SQLite-compatible mirror of the branches table (migration 1.1.0).
     *
     * INTEGER PRIMARY KEY AUTOINCREMENT is SQLite's equivalent of MySQL's
     * BIGINT AUTO_INCREMENT. Column names and semantics match the migration
     * exactly so behaviour proven here holds against MySQL.
     */
    private function createBranchesTable(): void
    {
        $table = $this->wpdb->prefix . 'awm_branches';

        $this->wpdb->query(
            "CREATE TABLE `{$table}` (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL DEFAULT '',
                name TEXT NOT NULL DEFAULT '',
                status TEXT NOT NULL DEFAULT 'active',
                timezone TEXT NOT NULL DEFAULT 'UTC',
                currency TEXT NOT NULL DEFAULT 'USD',
                operating_hours TEXT NULL,
                phone TEXT NULL DEFAULT NULL,
                email TEXT NULL DEFAULT NULL,
                address_line_1 TEXT NULL DEFAULT NULL,
                address_line_2 TEXT NULL DEFAULT NULL,
                city TEXT NULL DEFAULT NULL,
                country_code TEXT NULL DEFAULT NULL,
                is_default INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT '0000-00-00 00:00:00',
                updated_at TEXT NOT NULL DEFAULT '0000-00-00 00:00:00'
            )"
        );

        $this->wpdb->query("CREATE UNIQUE INDEX idx_branch_slug ON `{$table}` (slug)");
    }

    /**
     * SQLite-compatible mirror of the customers table (migration 1.2.0).
     *
     * Called by customer integration tests. The column layout matches the
     * migration exactly, including the UNIQUE (branch_id, phone) constraint that
     * enforces the customer identity rule, so behaviour proven here transfers to
     * MySQL.
     */
    protected function createCustomersTable(): void
    {
        $table = $this->wpdb->prefix . 'awm_customers';

        $this->wpdb->query(
            "CREATE TABLE `{$table}` (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                branch_id INTEGER NOT NULL,
                type TEXT NOT NULL DEFAULT 'individual',
                display_name TEXT NOT NULL DEFAULT '',
                first_name TEXT NULL DEFAULT NULL,
                last_name TEXT NULL DEFAULT NULL,
                company_name TEXT NULL DEFAULT NULL,
                phone TEXT NOT NULL DEFAULT '',
                email TEXT NULL DEFAULT NULL,
                status TEXT NOT NULL DEFAULT 'active',
                notes TEXT NULL,
                marketing_consent INTEGER NOT NULL DEFAULT 0,
                preferred_language TEXT NULL DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT '0000-00-00 00:00:00',
                updated_at TEXT NOT NULL DEFAULT '0000-00-00 00:00:00'
            )"
        );

        $this->wpdb->query(
            "CREATE UNIQUE INDEX idx_customer_branch_phone ON `{$table}` (branch_id, phone)"
        );
    }

    /**
     * SQLite-compatible mirror of the vehicles table (migration 1.3.0).
     *
     * Note: NO unique index on the plate. Plate uniqueness among active vehicles
     * is an application rule, not a database constraint (approved) — the mirror
     * reflects that so the integration tests exercise the real behaviour.
     */
    protected function createVehiclesTable(): void
    {
        $table = $this->wpdb->prefix . 'awm_vehicles';

        $this->wpdb->query(
            "CREATE TABLE `{$table}` (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                branch_id INTEGER NOT NULL,
                customer_id INTEGER NOT NULL,
                plate_display TEXT NOT NULL DEFAULT '',
                plate_comparable TEXT NOT NULL DEFAULT '',
                type TEXT NOT NULL DEFAULT 'car',
                vin TEXT NULL DEFAULT NULL,
                make TEXT NULL DEFAULT NULL,
                model TEXT NULL DEFAULT NULL,
                model_year INTEGER NULL DEFAULT NULL,
                color TEXT NULL DEFAULT NULL,
                status TEXT NOT NULL DEFAULT 'active',
                notes TEXT NULL,
                created_at TEXT NOT NULL DEFAULT '0000-00-00 00:00:00',
                updated_at TEXT NOT NULL DEFAULT '0000-00-00 00:00:00'
            )"
        );

        $this->wpdb->query("CREATE INDEX idx_vehicle_branch_plate ON `{$table}` (branch_id, plate_comparable)");
        $this->wpdb->query("CREATE INDEX idx_vehicle_customer ON `{$table}` (customer_id)");
    }

    /**
     * SQLite-compatible mirror of the bookings and booking_items tables.
     *
     * Two tables because a booking is an aggregate spanning both. The column
     * layout matches what BookingMapper writes, including the derived
     * performance columns (duration_minutes, total_minor_units, currency) that
     * are written but never read back during reconstitution.
     *
     * The UNIQUE (branch_id, reference) index is the real guard behind the
     * reference generator's uniqueness probe, so it is mirrored here.
     */
    protected function createBookingTables(): void
    {
        $bookings = $this->wpdb->prefix . 'awm_bookings';
        $items    = $this->wpdb->prefix . 'awm_booking_items';

        $this->wpdb->query(
            "CREATE TABLE `{$bookings}` (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                branch_id INTEGER NOT NULL,
                customer_id INTEGER NOT NULL,
                vehicle_id INTEGER NOT NULL,
                reference TEXT NOT NULL DEFAULT '',
                status TEXT NOT NULL DEFAULT 'scheduled',
                scheduled_start TEXT NOT NULL DEFAULT '0000-00-00 00:00:00',
                scheduled_end TEXT NOT NULL DEFAULT '0000-00-00 00:00:00',
                duration_minutes INTEGER NOT NULL DEFAULT 0,
                total_minor_units INTEGER NOT NULL DEFAULT 0,
                currency TEXT NOT NULL DEFAULT 'USD',
                notes TEXT NULL,
                created_at TEXT NOT NULL DEFAULT '0000-00-00 00:00:00',
                updated_at TEXT NOT NULL DEFAULT '0000-00-00 00:00:00'
            )"
        );

        $this->wpdb->query(
            "CREATE UNIQUE INDEX idx_booking_branch_reference ON `{$bookings}` (branch_id, reference)"
        );
        $this->wpdb->query(
            "CREATE INDEX idx_booking_branch_status_start ON `{$bookings}` (branch_id, status, scheduled_start)"
        );
        $this->wpdb->query("CREATE INDEX idx_booking_customer ON `{$bookings}` (customer_id)");
        $this->wpdb->query("CREATE INDEX idx_booking_vehicle ON `{$bookings}` (vehicle_id)");

        $this->wpdb->query(
            "CREATE TABLE `{$items}` (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                booking_id INTEGER NOT NULL,
                branch_id INTEGER NOT NULL,
                position INTEGER NOT NULL DEFAULT 0,
                service_id INTEGER NOT NULL DEFAULT 0,
                name_snapshot TEXT NOT NULL DEFAULT '',
                unit_price_minor INTEGER NOT NULL DEFAULT 0,
                currency TEXT NOT NULL DEFAULT 'USD',
                duration_minutes INTEGER NOT NULL DEFAULT 0,
                quantity INTEGER NOT NULL DEFAULT 1
            )"
        );

        $this->wpdb->query(
            "CREATE UNIQUE INDEX idx_booking_item_position ON `{$items}` (booking_id, position)"
        );
    }

    /**
     * Creates an arbitrary scoped table for exercising branch scoping.
     */
    protected function createScopedTable(string $name): void
    {
        $table = $this->wpdb->prefix . $name;

        $this->wpdb->query(
            "CREATE TABLE `{$table}` (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                branch_id INTEGER NOT NULL,
                label TEXT NOT NULL DEFAULT ''
            )"
        );
    }
}
