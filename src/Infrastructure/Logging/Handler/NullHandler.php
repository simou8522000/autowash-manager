<?php

declare(strict_types=1);

namespace AutoWash\Manager\Infrastructure\Logging\Handler;

use AutoWash\Manager\Infrastructure\Logging\LogRecord;

/**
 * Discards every record.
 *
 * Used in unit tests, and as the safe fallback during early bootstrap before
 * the database is known to be available. Having a real no-op handler means no
 * consumer ever has to null-check a logger.
 */
final class NullHandler implements HandlerInterface
{
    public function handle(LogRecord $record): void
    {
        // Intentionally empty.
    }
}
