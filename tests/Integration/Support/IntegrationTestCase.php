<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Support;

use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Provider\DatabaseProvider;
use AutoWashManager\Database\Migration\MigrationRegistry;
use AutoWashManager\Database\Schema\Tables;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * Base class for integration tests that need a real database.
 *
 * Boots a fresh in-memory SQLite database per test, installs it as the global
 * $wpdb (which Tables reads for the prefix), and builds the schema by running
 * the plugin's own migrations. "Fresh per test" is deliberate: shared state
 * between tests is a classic source of order-dependent failures.
 *
 * THE MIGRATIONS ARE THE ONLY SCHEMA DEFINITION. This class used to carry a
 * handwritten SQLite mirror of every table — a second description of the same
 * schema, kept in step with the migrations by hand and by hope. Nothing verified
 * that the two agreed, so a migration could gain a column, an index or a default
 * that the tests never saw, and the suite would keep passing while proving
 * something about a schema the product does not ship. Those mirrors are gone.
 *
 * What runs here is the real DDL from the real migration classes, resolved from
 * DatabaseProvider so the list cannot drift either: a migration registered for
 * production is automatically part of every integration test, and one that is
 * not registered is absent from both. SqliteSchemaTranslator rewrites that MySQL
 * DDL for SQLite and refuses anything it does not model, so a construct the
 * harness cannot represent fails loudly instead of being approximated.
 *
 * TWO ENGINES, ONE SUITE. Which database this runs against is decided by
 * TestDatabase from the environment: MySQL when connection details are present,
 * SQLite otherwise. The same tests, the same migrations and the same assertions
 * run either way — there is no second suite, because a second suite is a second
 * thing to keep in step and the half nobody runs is the half that rots.
 *
 * ISOLATION DIFFERS BY NECESSITY, NOT BY CHOICE. On SQLite each test gets its
 * own in-memory database, which is free. MySQL has no equivalent: creating and
 * migrating a schema per test would mean thousands of DDL statements, and MySQL
 * DDL is neither cheap nor transactional. So MySQL migrates once per process and
 * truncates between tests. Truncation resets AUTO_INCREMENT, so identifiers
 * still start at 1 and tests that assert on ids behave identically.
 */
abstract class IntegrationTestCase extends TestCase
{
    protected FakeWpdb $wpdb;

    /**
     * The MySQL connection is shared across the whole process. Reconnecting and
     * re-migrating per test is what makes a MySQL suite unusably slow.
     */
    private static ?FakeWpdb $sharedMySql = null;

    /**
     * Non-migration tables a test created, dropped in tearDown.
     *
     * Only matters on MySQL, where the database outlives the test. On SQLite the
     * whole database is discarded, so nothing can leak — but tracking them
     * unconditionally keeps one code path instead of two.
     *
     * @var list<string>
     */
    private array $temporaryTables = [];

    protected function setUp(): void
    {
        require_once __DIR__ . '/wp-functions.php';

        $this->wpdb                    = $this->connect();
        $GLOBALS['wpdb']               = $this->wpdb;
        $GLOBALS['awm_test_options']   = [];
        $GLOBALS['awm_test_timezone']  = 'UTC';
        $GLOBALS['awm_test_blogname']  = 'Test Wash';
    }

    /**
     * Returns a migrated database, connecting and migrating as the engine
     * requires.
     */
    private function connect(): FakeWpdb
    {
        $database = TestDatabase::fromEnvironment();

        if (!$database->isMySql()) {
            $wpdb            = new FakeWpdb($database);
            $GLOBALS['wpdb'] = $wpdb;

            $this->migrate($wpdb);

            return $wpdb;
        }

        if (null === self::$sharedMySql) {
            $wpdb                = new FakeWpdb($database);
            $GLOBALS['wpdb']     = $wpdb;
            self::$sharedMySql   = $wpdb;

            $this->dropEverything($wpdb);
            $this->migrate($wpdb);

            return $wpdb;
        }

        $GLOBALS['wpdb'] = self::$sharedMySql;

        $this->truncateEverything(self::$sharedMySql);

        return self::$sharedMySql;
    }

    /**
     * Empties every plugin table without touching its structure.
     *
     * TRUNCATE rather than DELETE because it resets AUTO_INCREMENT, which the
     * SQLite path gets for free from a fresh database. Without that, the second
     * test in a class would see identifiers starting at 40 and assertions about
     * generated ids would fail for reasons that have nothing to do with the code
     * under test.
     */
    private function truncateEverything(FakeWpdb $wpdb): void
    {
        if ($wpdb->pdo()->inTransaction()) {
            // A test that failed mid-transaction leaves one open; TRUNCATE
            // performs an implicit commit and would silently persist it.
            $wpdb->pdo()->rollBack();
        }

        foreach (Tables::all() as $table) {
            $wpdb->query(sprintf('TRUNCATE TABLE `%s`', $table));
        }
    }

    /**
     * Removes the plugin's tables so the process starts from nothing.
     *
     * A MySQL database persists between runs, so without this a schema left by
     * an earlier version of the migrations would be reused — and the suite would
     * be testing whatever happened to be there rather than what the migrations
     * build.
     */
    private function dropEverything(FakeWpdb $wpdb): void
    {
        foreach (Tables::all() as $table) {
            $wpdb->query(sprintf('DROP TABLE IF EXISTS `%s`', $table));
        }
    }

    /**
     * Applies every migration the plugin ships, in registry order.
     *
     * The list comes from DatabaseProvider rather than from a copy kept here,
     * because a second list is a second thing to forget. Registering a migration
     * for production is therefore the only step needed to have it cover the
     * integration suite as well.
     *
     * Migrations are invoked directly rather than through Migrator: Migrator
     * adds version bookkeeping, option storage and locking, none of which say
     * anything about the schema, and all of which would put machinery between a
     * failing test and the DDL that caused it.
     */
    protected function migrate(FakeWpdb $wpdb): void
    {
        foreach (self::migrations($wpdb) as $migration) {
            $migration->up();
        }
    }

    /**
     * Every migration the plugin ships, in registry order.
     *
     * @return list<\AutoWashManager\Database\Migration\MigrationInterface>
     */
    protected static function migrations(FakeWpdb $wpdb): array
    {
        $container = new Container();
        $container->instance(wpdb::class, $wpdb);

        (new DatabaseProvider())->register($container);

        /** @var MigrationRegistry $registry */
        $registry = $container->get(MigrationRegistry::class);

        return $registry->all();
    }

    // -----------------------------------------------------------------------
    // Schema inspection
    //
    // Tests used to read `sqlite_master` and `PRAGMA table_info` directly, which
    // silently made them SQLite-only. Asking the harness instead means the same
    // assertion answers on both engines — and it is what lets the MySQL run
    // verify engine, charset and collation at all.
    // -----------------------------------------------------------------------

    /**
     * Every table in the database carrying the plugin's prefix and marker.
     *
     * @return list<string>
     */
    protected function pluginTableNames(): array
    {
        $prefix = $this->wpdb->prefix . 'awm_';

        $sql = $this->wpdb->isMySql()
            ? sprintf(
                "SELECT TABLE_NAME AS name FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '%s%%'",
                $prefix
            )
            : sprintf(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE '%s%%'",
                $prefix
            );

        $names = [];

        foreach ($this->wpdb->get_results($sql) as $row) {
            $names[] = (string) $row['name'];
        }

        return $names;
    }

    protected function tableExistsInDatabase(string $table): bool
    {
        return in_array($table, $this->pluginTableNames(), true);
    }

    /**
     * Column names of a table, in declaration order.
     *
     * @return list<string>
     */
    protected function columnNames(string $table): array
    {
        if (!$this->wpdb->isMySql()) {
            $names = [];

            foreach ($this->wpdb->get_results(sprintf('PRAGMA table_info(`%s`)', $table)) as $row) {
                $names[] = (string) $row['name'];
            }

            return $names;
        }

        $names = [];

        foreach (
            $this->wpdb->get_results(
                sprintf(
                    "SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '%s'
                     ORDER BY ORDINAL_POSITION",
                    $table
                )
            ) as $row
        ) {
            $names[] = (string) $row['name'];
        }

        return $names;
    }

    /**
     * Index names on a table.
     *
     * SQLite scopes index names per database and the translator prefixes them
     * with the table, so a caller comparing names must match on a substring
     * rather than on equality.
     *
     * @return list<string>
     */
    protected function indexNames(string $table): array
    {
        $sql = $this->wpdb->isMySql()
            ? sprintf(
                "SELECT DISTINCT INDEX_NAME AS name FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '%s'",
                $table
            )
            : sprintf(
                "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = '%s'",
                $table
            );

        $names = [];

        foreach ($this->wpdb->get_results($sql) as $row) {
            $names[] = (string) $row['name'];
        }

        return $names;
    }

    protected function requireMySql(): void
    {
        if (!$this->wpdb->isMySql()) {
            self::markTestSkipped(
                'Requires MySQL. Set AWM_TEST_DB_NAME (and host/user/password) to run this.'
            );
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryTables as $table) {
            $this->wpdb->query(sprintf('DROP TABLE IF EXISTS `%s`', $table));
        }

        $this->temporaryTables = [];

        unset($GLOBALS['wpdb']);
    }

    /**
     * Creates an arbitrary scoped table for exercising branch scoping.
     *
     * The one table here that is not a migration, because it is not part of the
     * product: AbstractRepository's branch scoping is generic, and proving it
     * needs a table that belongs to no module. Written in the same MySQL dialect
     * as the migrations rather than in SQLite's, so it travels the same
     * translation path as real schema and cannot quietly diverge from it.
     */
    protected function createScopedTable(string $name): void
    {
        $table = $this->wpdb->prefix . $name;

        // Registered for teardown and dropped first: on MySQL the database
        // outlives the test, so a leftover would both fail the second creation
        // and pollute the table-registry assertions in another class.
        $this->temporaryTables[] = $table;

        $this->wpdb->query(sprintf('DROP TABLE IF EXISTS `%s`', $table));

        $this->wpdb->query(
            "CREATE TABLE `{$table}` (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                branch_id BIGINT UNSIGNED NOT NULL,
                label VARCHAR(191) NOT NULL DEFAULT '',
                PRIMARY KEY  (id)
            )"
        );
    }
}
