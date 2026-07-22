<?php

declare(strict_types=1);

namespace AutoWash\Manager\Infrastructure\Logging;

use AutoWash\Manager\Core\Logging\LogLevel;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A single immutable log entry passed to handlers.
 *
 * Timestamps are UTC without exception (ARCHITECTURE.md §10.5). A support
 * engineer correlating a customer's report against the log cannot do so
 * reliably if entries are recorded in a site-local timezone that shifts twice a
 * year.
 */
final readonly class LogRecord
{
    public DateTimeImmutable $timestamp;

    /**
     * @param array<string, mixed> $context Already redacted.
     */
    public function __construct(
        public LogLevel $level,
        public string $message,
        public array $context = [],
        ?DateTimeImmutable $timestamp = null,
    ) {
        $this->timestamp = $timestamp ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * JSON representation of the context, safe for column storage.
     *
     * Falls back to an error marker rather than throwing: a context value that
     * cannot be encoded (a resource, a recursive structure) must not prevent the
     * entry itself from being recorded.
     */
    public function contextAsJson(): string
    {
        if ($this->context === []) {
            return '{}';
        }

        $encoded = wp_json_encode($this->context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (!is_string($encoded)) {
            return '{"_error":"context could not be encoded"}';
        }

        return $encoded;
    }
}
