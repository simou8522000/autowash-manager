<?php

declare(strict_types=1);

namespace AutoWash\Manager\Database\Migration;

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
