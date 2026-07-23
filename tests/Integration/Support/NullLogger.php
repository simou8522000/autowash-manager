<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Support;

use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Logging\LogLevel;

/**
 * A logger that discards everything, for tests whose subject is not logging.
 */
final class NullLogger implements LoggerInterface
{
    /** @param array<string, mixed> $context */
    public function emergency(string $message, array $context = []): void
    {
    }

    /** @param array<string, mixed> $context */
    public function alert(string $message, array $context = []): void
    {
    }

    /** @param array<string, mixed> $context */
    public function critical(string $message, array $context = []): void
    {
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void
    {
    }

    /** @param array<string, mixed> $context */
    public function notice(string $message, array $context = []): void
    {
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
    }

    /** @param array<string, mixed> $context */
    public function debug(string $message, array $context = []): void
    {
    }

    /** @param array<string, mixed> $context */
    public function log(LogLevel $level, string $message, array $context = []): void
    {
    }
}
