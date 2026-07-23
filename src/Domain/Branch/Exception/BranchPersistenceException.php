<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch\Exception;

use AutoWashManager\Domain\Branch\Slug;
use RuntimeException;

/**
 * Raised when a branch cannot be written.
 *
 * Distinguishes a slug collision from a generic failure, because the two have
 * different remedies: the first is a user error with an obvious fix, the second
 * is an operational problem for support.
 */
final class BranchPersistenceException extends RuntimeException
{
    public static function duplicateSlug(Slug $slug): self
    {
        return new self(
            sprintf('A branch with the slug "%s" already exists. Slugs must be unique.', $slug->value)
        );
    }

    public static function writeFailed(string $operation, string $dbError = ''): self
    {
        return new self(
            sprintf(
                'Branch %s failed.%s',
                $operation,
                '' !== $dbError ? ' Database reported: ' . $dbError : ''
            )
        );
    }
}
