<?php

declare(strict_types=1);

namespace AutoWash\Manager\Database\Migration;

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
    public function __construct(
        protected readonly wpdb $wpdb,
    ) {
    }

    /**
     * Creates or updates a table via dbDelta().
     *
     * @param string $table Fully-prefixed table name.
     * @param string $body  Column and key definitions, without the surrounding
     *                      CREATE TABLE wrapper.
     */
    protected function createTable(string $table, string $body): void
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sql = sprintf(
            "CREATE TABLE %s (\n%s\n) %s",
            $table,
            $body,
            $this->wpdb->get_charset_collate()
        );

        dbDelta($sql);

        if (!$this->tableExists($table)) {
            throw MigrationFailedException::tableNotCreated($table, $this->wpdb->last_error);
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
