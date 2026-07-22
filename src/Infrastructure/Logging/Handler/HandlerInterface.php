<?php

declare(strict_types=1);

namespace AutoWash\Manager\Infrastructure\Logging\Handler;

use AutoWash\Manager\Infrastructure\Logging\LogRecord;

/**
 * Destination for log records.
 *
 * Handlers are deliberately trivial to implement so that new destinations —
 * Slack, an external log aggregator, a customer's own webhook — can be added
 * without touching the logger.
 */
interface HandlerInterface
{
    /**
     * Writes a record. May throw; the Logger contains all failures.
     */
    public function handle(LogRecord $record): void;
}
