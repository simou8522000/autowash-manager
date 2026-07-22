<?php

declare(strict_types=1);

namespace AutoWash\Manager\Domain\Shared\Exception;

use InvalidArgumentException;

/**
 * Raised when a value object is given input it cannot represent.
 *
 * Messages are plain, untranslated, developer-facing strings. Domain code must
 * not call WordPress translation functions — Domain runs with WordPress
 * unloaded (ARCHITECTURE.md §7). User-facing wording is produced at the
 * presentation boundary, where the failure is caught and rendered.
 */
final class InvalidValueException extends InvalidArgumentException
{
    public static function because(string $type, string $reason, string $given = ''): self
    {
        return new self(
            sprintf(
                '%s is invalid: %s%s',
                $type,
                $reason,
                '' !== $given ? sprintf(' (given: "%s")', $given) : ''
            )
        );
    }

    public static function currencyMismatch(string $left, string $right): self
    {
        return new self(
            sprintf(
                'Cannot operate on Money values of different currencies: %s and %s. '
                . 'Convert explicitly before combining.',
                $left,
                $right
            )
        );
    }
}
