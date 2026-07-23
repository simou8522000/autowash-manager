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
