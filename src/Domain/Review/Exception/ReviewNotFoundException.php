<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Review\Exception;

use AutoWashManager\Domain\Review\ReviewId;
use RuntimeException;

/**
 * Raised when a review that must exist does not.
 *
 * Thrown by get(), never by find() — the pair states the caller's intent.
 */
final class ReviewNotFoundException extends RuntimeException
{
    public static function withId(ReviewId $id): self
    {
        return new self(sprintf('No review exists with ID %d.', $id->toInt()));
    }
}
