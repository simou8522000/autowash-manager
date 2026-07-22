<?php

declare(strict_types=1);

namespace AutoWash\Manager\Infrastructure\Logging\Handler;

use AutoWash\Manager\Infrastructure\Logging\LogRecord;

/**
 * Writes to PHP's error log via error_log().
 *
 * Registered only when WP_DEBUG is enabled. Its value is during development and
 * during a support session where the database log is itself unavailable — for
 * example when a migration has failed and `autowash_logs` does not yet exist.
 */
final class ErrorLogHandler implements HandlerInterface
{
    public function handle(LogRecord $record): void
    {
        $line = sprintf(
            '[AutoWash Manager] %s: %s %s',
            strtoupper($record->level->value),
            $record->message,
            $record->context === [] ? '' : $record->contextAsJson()
        );

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        error_log(rtrim($line));
    }
}
