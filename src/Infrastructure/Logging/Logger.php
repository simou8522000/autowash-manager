<?php

declare(strict_types=1);

namespace AutoWash\Manager\Infrastructure\Logging;

use AutoWash\Manager\Core\Logging\LoggerInterface;
use AutoWash\Manager\Core\Logging\LogLevel;
use AutoWash\Manager\Infrastructure\Logging\Handler\HandlerInterface;
use Throwable;

/**
 * Logger that fans records out to a set of handlers.
 *
 * Two guarantees this class must never break:
 *
 * 1. Logging never breaks the request. Every handler call is wrapped; a full
 *    disk, an unwritable directory or a missing table produces no user-visible
 *    error. A plugin that white-screens because it could not write a log entry
 *    has inverted its own priorities.
 *
 * 2. Secrets never reach a handler. The redactor runs before any handler sees
 *    the context, so an API key accidentally passed in context cannot be
 *    persisted to a table an operator might later export and email to support.
 */
final class Logger implements LoggerInterface
{
    /**
     * @param list<HandlerInterface> $handlers
     */
    public function __construct(
        private readonly array $handlers,
        private readonly SecretRedactor $redactor,
        private readonly LogLevel $minimumLevel = LogLevel::Warning,
    ) {
    }

    public function emergency(string $message, array $context = []): void
    {
        $this->log(LogLevel::Emergency, $message, $context);
    }

    public function alert(string $message, array $context = []): void
    {
        $this->log(LogLevel::Alert, $message, $context);
    }

    public function critical(string $message, array $context = []): void
    {
        $this->log(LogLevel::Critical, $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->log(LogLevel::Error, $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->log(LogLevel::Warning, $message, $context);
    }

    public function notice(string $message, array $context = []): void
    {
        $this->log(LogLevel::Notice, $message, $context);
    }

    public function info(string $message, array $context = []): void
    {
        $this->log(LogLevel::Info, $message, $context);
    }

    public function debug(string $message, array $context = []): void
    {
        $this->log(LogLevel::Debug, $message, $context);
    }

    public function log(LogLevel $level, string $message, array $context = []): void
    {
        if (!$level->passes($this->minimumLevel)) {
            return;
        }

        $record = new LogRecord(
            level: $level,
            message: $message,
            context: $this->redactor->redact($context),
        );

        foreach ($this->handlers as $handler) {
            try {
                $handler->handle($record);
            } catch (Throwable) {
                // Deliberately swallowed — see guarantee 1 in the class docblock.
                // Nowhere left to report this: the reporting mechanism is what failed.
                continue;
            }
        }
    }
}
