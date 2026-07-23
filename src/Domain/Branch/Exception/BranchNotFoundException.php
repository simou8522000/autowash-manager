<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch\Exception;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Slug;
use RuntimeException;

/**
 * Raised when a branch that must exist does not.
 *
 * Thrown only by get(), never by find(). The pair exists so a caller states
 * which case it is in: find() for "look and see", get() for "this must be
 * there, and if it is not, something is broken".
 */
final class BranchNotFoundException extends RuntimeException
{
    public static function withId(BranchId $id): self
    {
        return new self(sprintf('No branch exists with ID %d.', $id->toInt()));
    }

    public static function withSlug(Slug $slug): self
    {
        return new self(sprintf('No branch exists with slug "%s".', $slug->value));
    }

    public static function noDefault(): self
    {
        return new self(
            'No default branch exists. This indicates the plugin activation seed did not run; '
            . 'deactivating and reactivating the plugin will re-run it.'
        );
    }
}
