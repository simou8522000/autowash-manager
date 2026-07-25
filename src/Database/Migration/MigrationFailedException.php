<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration;

use RuntimeException;
use Throwable;

/**
 * Raised when a migration cannot be applied.
 *
 * A failed migration is a critical event: the schema is now in an intermediate
 * state and the plugin may be unable to function. It is logged at critical
 * level and surfaced to the operator as an admin notice rather than being
 * silently swallowed.
 */
final class MigrationFailedException extends RuntimeException
{
    public static function tableNotCreated(string $table, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Table "%s" was not created.%s',
                $table,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }

    /**
     * The table exists but is on an engine that cannot honour a transaction.
     *
     * Reported as a migration failure rather than a warning: the plugin's
     * rollback and post-commit event guarantees are unimplementable here, so
     * continuing would mean running with a safety property the code assumes and
     * the database does not provide.
     */
    public static function engineNotTransactional(string $table, string $actual, string $required): self
    {
        return new self(
            sprintf(
                'Table "%s" was created on the %s storage engine, but %s is required. '
                . 'Transactions are silently ignored on %s, so a failed write cannot be rolled back. '
                . 'Enable %s on this database server and reinstall.',
                $table,
                $actual,
                $required,
                $actual,
                $required
            )
        );
    }

    public static function columnNotAdded(string $table, string $column, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Column "%s" could not be added to table "%s".%s',
                $column,
                $table,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }

    public static function indexNotAdded(string $table, string $index, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Index "%s" could not be added to table "%s".%s',
                $index,
                $table,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }

    public static function forMigration(string $version, Throwable $previous): self
    {
        return new self(
            sprintf('Migration %s failed: %s', $version, $previous->getMessage()),
            0,
            $previous
        );
    }

    public static function lockNotAcquired(): self
    {
        return new self(
            'Could not acquire the migration lock. Another process is already migrating the database.'
        );
    }
}
