<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Logging;

/**
 * Severity levels, mirroring RFC 5424 and PSR-3.
 *
 * An enum rather than string constants: a string constant permits an invalid
 * value to be passed and only fails at the point of use, whereas an enum makes
 * an invalid level unrepresentable (ARCHITECTURE.md §15.1).
 */
enum LogLevel: string
{
    case Emergency = 'emergency';
    case Alert     = 'alert';
    case Critical  = 'critical';
    case Error     = 'error';
    case Warning   = 'warning';
    case Notice    = 'notice';
    case Info      = 'info';
    case Debug     = 'debug';

    /**
     * Numeric severity. Lower is more severe, matching syslog.
     */
    public function severity(): int
    {
        return match ($this) {
            self::Emergency => 0,
            self::Alert     => 1,
            self::Critical  => 2,
            self::Error     => 3,
            self::Warning   => 4,
            self::Notice    => 5,
            self::Info      => 6,
            self::Debug     => 7,
        };
    }

    /**
     * Whether this level should be recorded given a configured minimum.
     */
    public function passes(self $minimum): bool
    {
        return $this->severity() <= $minimum->severity();
    }

    /**
     * Resolves a level from a stored string, falling back safely.
     *
     * Configuration is operator-editable and may hold an unexpected value; an
     * invalid setting must not take the logger down.
     */
    public static function fromStringOrDefault(string $value, self $default = self::Warning): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? $default;
    }
}
