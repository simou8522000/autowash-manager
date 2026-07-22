<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Logging;

/**
 * Logging contract.
 *
 * Signature-compatible with PSR-3 but declared locally rather than depending on
 * the `psr/log` package (ADR-013). The `psr/log` case is stronger than most:
 * versions 1.x and 3.x carry incompatible method signatures, and it is one of
 * the most frequently duplicated packages in the WordPress ecosystem. Two
 * plugins shipping different major versions produce a fatal error, and the
 * plugin that loaded second is usually blamed.
 *
 * NOTE ON PLACEMENT — this interface lives in Core, not Infrastructure, although
 * its implementations live in Infrastructure. Application services must be able
 * to log, and ARCHITECTURE.md §7 forbids Application from depending on
 * Infrastructure. Placing the contract in Core resolves that cleanly: everyone
 * may depend on the abstraction, only the composition root knows the concrete.
 *
 * Context arrays must use structured values rather than interpolated strings.
 * `$logger->info('Booking created', ['booking_id' => 42])` is filterable and
 * machine-readable; "Booking 42 created" is neither.
 *
 * @see \AutoWash\Manager\Infrastructure\Logging\Logger
 */
interface LoggerInterface
{
    /**
     * System is unusable.
     *
     * @param array<string, mixed> $context
     */
    public function emergency(string $message, array $context = []): void;

    /**
     * Action must be taken immediately.
     *
     * @param array<string, mixed> $context
     */
    public function alert(string $message, array $context = []): void;

    /**
     * Critical conditions — data corruption, failed migration.
     *
     * @param array<string, mixed> $context
     */
    public function critical(string $message, array $context = []): void;

    /**
     * Runtime errors that do not require immediate action but must be logged.
     *
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void;

    /**
     * Exceptional occurrences that are not errors — retryable API failure,
     * deprecated usage, rejected input.
     *
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void;

    /**
     * Normal but significant events.
     *
     * @param array<string, mixed> $context
     */
    public function notice(string $message, array $context = []): void;

    /**
     * Interesting events — booking created, migration applied.
     *
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void;

    /**
     * Detailed debug information. Never enabled in production by default.
     *
     * @param array<string, mixed> $context
     */
    public function debug(string $message, array $context = []): void;

    /**
     * Logs at an arbitrary level.
     *
     * @param array<string, mixed> $context
     */
    public function log(LogLevel $level, string $message, array $context = []): void;
}
