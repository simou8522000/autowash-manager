<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Review;

use AutoWashManager\Domain\Shared\AbstractId;

/**
 * Identifier for a review.
 *
 * Surrogate identity, like every other aggregate. A review is anonymous to the
 * outside world — it is referenced by this numeric id, never by its author's
 * name or the booking it followed.
 */
final readonly class ReviewId extends AbstractId
{
    protected static function label(): string
    {
        return 'Review ID';
    }
}
