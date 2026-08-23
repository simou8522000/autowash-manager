<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Review;

use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * A star rating: a whole number from 1 to 5.
 *
 * A value object rather than a bare int so the 1..5 rule lives in one place and
 * an out-of-range rating cannot exist anywhere in the domain. Half-stars and a
 * 0..10 scale are deliberately not modelled — a five-star scale is the whole
 * contract, and widening it later is an additive change, not a migration of
 * meaning.
 */
final readonly class Rating
{
    public const MIN = 1;
    public const MAX = 5;

    private function __construct(
        public int $value,
    ) {
    }

    /**
     * @throws InvalidValueException When the value is outside 1..5.
     */
    public static function of(int $value): self
    {
        if ($value < self::MIN || $value > self::MAX) {
            throw InvalidValueException::because(
                'Rating',
                sprintf('must be a whole number between %d and %d', self::MIN, self::MAX),
                (string) $value
            );
        }

        return new self($value);
    }

    /**
     * Rebuilds from a stored value, clamping to the valid range rather than
     * throwing — a stored row was validated on the way in, and failing closed
     * keeps a historical review loadable if the bounds ever change. Repository
     * mapper only.
     *
     * @internal
     */
    public static function reconstitute(int $value): self
    {
        return new self(max(self::MIN, min(self::MAX, $value)));
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
