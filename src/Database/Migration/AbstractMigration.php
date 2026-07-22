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

        global $wpdb;

        $sql = sprintf(
            "CREATE TABLE %s (\n%s\n) %s",
            $table,
            $body,
            $wpdb->get_charset_collate()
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
        $found = $this->wpdb->get_var(
            $this->wpdb->prepare('SHOW TABLES LIKE %s', $this->wpdb->esc_like($table))
        );

        return is_string($found) && $found === $table;
    }

    /**
     * Whether a column exists on a table.
     *
     * Used to make column additions idempotent, so a migration interrupted by a
     * host timeout can be safely re-run.
     */
    protected function columnExists(string $table, string $column): bool
    {
        $found = $this->wpdb->get_var(
            $this->wpdb->prepare(
                sprintf('SHOW COLUMNS FROM `%s` LIKE %%s', str_replace('`', '', $table)),
                $this->wpdb->esc_like($column)
            )
        );

        return is_string($found) && $found === $column;
    }

    /**
     * Whether an index exists on a table.
     */
    protected function indexExists(string $table, string $index): bool
    {
        $found = $this->wpdb->get_var(
            $this->wpdb->prepare(
                sprintf('SHOW INDEX FROM `%s` WHERE Key_name = %%s', str_replace('`', '', $table)),
                $index
            )
        );

        return null !== $found;
    }
}
