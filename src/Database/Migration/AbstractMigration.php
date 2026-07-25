<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration;

use wpdb;

/**
 * Base for migrations, providing safe schema primitives.
 *
 * The helpers here exist because raw dbDelta() has sharp edges that are easy to
 * hit and hard to notice: it is whitespace-sensitive, requires two spaces after
 * PRIMARY KEY, and silently ignores much of what it is given rather than
 * reporting failure.
 */
abstract class AbstractMigration implements MigrationInterface
{
    /**
     * The only storage engine this plugin's transaction handling works on.
     *
     * MyISAM accepts START TRANSACTION and ROLLBACK and silently ignores both,
     * which is worse than rejecting them: a rolled-back write stays committed,
     * and TransactionManager releases the deferred domain events for it anyway.
     * The ADR-010 post-commit guarantee rests entirely on this engine.
     */
    private const REQUIRED_ENGINE = 'InnoDB';

    public function __construct(
        protected readonly wpdb $wpdb,
    ) {
    }

    /**
     * Creates or updates a table via dbDelta(), then proves it is transactional.
     *
     * @param string $table Fully-prefixed table name.
     * @param string $body  Column and key definitions, without the surrounding
     *                      CREATE TABLE wrapper.
     *
     * @throws MigrationFailedException When the table is absent afterwards, or
     *                                  exists on a non-transactional engine.
     */
    protected function createTable(string $table, string $body): void
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta($this->createTableSql($table, $body));

        if (!$this->tableExists($table)) {
            throw MigrationFailedException::tableNotCreated($table, $this->wpdb->last_error);
        }

        $this->assertTransactionalEngine($table);
    }

    /**
     * Builds the statement handed to dbDelta().
     *
     * ENGINE IS REQUESTED EXPLICITLY rather than left to the server default.
     * Every supported MySQL defaults to InnoDB, but "the default is currently
     * what we need" is a coincidence, not a guarantee — and a host that changed
     * `default_storage_engine` would silently give every table MyISAM.
     *
     * Extracted from createTable() so the requested engine can be asserted by a
     * test. dbDelta() ships with WordPress and the suite runs with WordPress
     * unloaded, so createTable() itself cannot be executed there; without this
     * seam the engine clause would be unverifiable, which is the exact failure
     * this change exists to correct.
     */
    protected function createTableSql(string $table, string $body): string
    {
        return sprintf(
            "CREATE TABLE %s (\n%s\n) ENGINE=%s %s",
            $table,
            $body,
            self::REQUIRED_ENGINE,
            $this->wpdb->get_charset_collate()
        );
    }

    /**
     * Fails the migration if the table did not come back on InnoDB.
     *
     * Requesting the engine is not sufficient on its own. When InnoDB is
     * unavailable, MySQL does not necessarily reject the statement: unless
     * NO_ENGINE_SUBSTITUTION is in force it substitutes the default engine and
     * emits a warning nobody reads. The table then exists, dbDelta reports
     * success, and every transaction in the plugin becomes a silent no-op. This
     * check is what turns that into a loud, actionable failure at install time
     * rather than corrupt data months later.
     *
     * AN UNANSWERABLE QUERY IS NOT TREATED AS A FAILURE. A host that denies
     * information_schema tells us nothing about the engine, and refusing to
     * install on that evidence would break working sites to punish a permissions
     * setting. The engine is still requested; only a definite contrary answer
     * aborts.
     *
     * @throws MigrationFailedException
     */
    protected function assertTransactionalEngine(string $table): void
    {
        $engine = $this->tableEngine($table);

        if (null === $engine) {
            return;
        }

        if (0 !== strcasecmp($engine, self::REQUIRED_ENGINE)) {
            throw MigrationFailedException::engineNotTransactional(
                $table,
                $engine,
                self::REQUIRED_ENGINE
            );
        }
    }

    /**
     * The storage engine a table is actually on, or null if it cannot be read.
     *
     * information_schema for the same reason as columnExists(): the table name
     * can then be a bound parameter rather than an interpolated identifier.
     */
    protected function tableEngine(string $table): ?string
    {
        $wpdb = $this->wpdb;

        $engine = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT ENGINE FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = %s
                 LIMIT 1',
                $table
            )
        );

        return is_string($engine) && '' !== $engine ? $engine : null;
    }

    /**
     * Adds a column to an existing table, if it is not already there.
     *
     * NOT dbDelta(). dbDelta only understands CREATE TABLE and would need the
     * whole table redeclared to add one column — which would mean a second copy
     * of DDL that the original migration already owns, and a second thing to
     * keep in step. A migration that adds a column should state only the column
     * it adds.
     *
     * Idempotent, so a run interrupted by a host timeout can be repeated safely.
     * That is what columnExists() was written for.
     *
     * @param string $definition Column definition without the name, e.g.
     *                           "VARCHAR(150) NOT NULL DEFAULT ''".
     *
     * @throws MigrationFailedException
     */
    protected function addColumn(string $table, string $column, string $definition): void
    {
        if ($this->columnExists($table, $column)) {
            return;
        }

        $sql = sprintf('ALTER TABLE `%s` ADD COLUMN `%s` %s', $table, $column, $definition);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL identifiers cannot be bound; the table comes from Tables and the column and definition from migration constants. No caller-supplied value reaches this statement.
        if (false === $this->wpdb->query($sql)) {
            throw MigrationFailedException::columnNotAdded($table, $column, $this->wpdb->last_error);
        }
    }

    /**
     * Adds an index to an existing table, if it is not already there.
     *
     * @param list<string> $columns
     *
     * @throws MigrationFailedException
     */
    protected function addIndex(string $table, string $index, array $columns): void
    {
        if ($this->indexExists($table, $index)) {
            return;
        }

        $sql = sprintf(
            'CREATE INDEX `%s` ON `%s` (%s)',
            $index,
            $table,
            implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $columns))
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL identifiers cannot be bound; every name here originates in Tables or a migration constant.
        if (false === $this->wpdb->query($sql)) {
            throw MigrationFailedException::indexNotAdded($table, $index, $this->wpdb->last_error);
        }
    }

    /**
     * Whether a table exists.
     *
     * SHOW TABLES LIKE is used rather than information_schema because it is
     * substantially faster on hosts with very large schemas, and it is the
     * approach WordPress core itself takes.
     */
    protected function tableExists(string $table): bool
    {
        // Aliased to a local $wpdb so that WPCS recognises the prepare() call.
        // The sniff detects the global variable name, not an injected instance,
        // so `$this->wpdb->prepare()` is reported as unprepared SQL. The alias
        // keeps the static check meaningful rather than suppressing it.
        $wpdb = $this->wpdb;

        $found = $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))
        );

        return is_string($found) && $found === $table;
    }

    /**
     * Whether a column exists on a table.
     *
     * Used to make column additions idempotent, so a migration interrupted by a
     * host timeout can be safely re-run.
     *
     * Queries information_schema rather than SHOW COLUMNS because the table name
     * can then be a bound parameter. SHOW COLUMNS requires the identifier to be
     * interpolated into the statement, which means a non-literal query string —
     * the exact shape that hides SQL injection, and which static analysis
     * correctly refuses to accept.
     */
    protected function columnExists(string $table, string $column): bool
    {
        $wpdb = $this->wpdb;

        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = %s
                   AND COLUMN_NAME = %s
                 LIMIT 1',
                $table,
                $column
            )
        );

        return null !== $found;
    }

    /**
     * Whether an index exists on a table.
     *
     * information_schema for the same reason as columnExists().
     */
    protected function indexExists(string $table, string $index): bool
    {
        $wpdb = $this->wpdb;

        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT INDEX_NAME FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = %s
                   AND INDEX_NAME = %s
                 LIMIT 1',
                $table,
                $index
            )
        );

        return null !== $found;
    }
}
