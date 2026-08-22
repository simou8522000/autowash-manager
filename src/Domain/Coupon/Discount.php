<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Coupon;

use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * A coupon's discount: a type paired with the value that type requires.
 *
 * The two travel together and are validated as a pair because the value's
 * meaning depends on the type — a percentage must be 1..100, a fixed amount must
 * be a positive integer in the branch's currency minor units. Splitting them
 * would let an invalid combination exist (a 500% off, a negative fixed amount).
 *
 * A fixed discount carries no currency of its own: a coupon belongs to one
 * branch, which has one currency, so the amount is interpreted in that currency
 * at read time — the same single-currency assumption the reporting layer makes.
 */
final readonly class Discount
{
    private function __construct(
        public DiscountType $type,
        public int $value,
    ) {
    }

    /**
     * @throws InvalidValueException When the percentage is not 1..100.
     */
    public static function percentage(int $percent): self
    {
        if ($percent < 1 || $percent > 100) {
            throw InvalidValueException::because(
                'Coupon percentage',
                'must be between 1 and 100',
                (string) $percent
            );
        }

        return new self(DiscountType::Percentage, $percent);
    }

    /**
     * @param int $minorUnits The amount off, in the branch currency's minor units.
     *
     * @throws InvalidValueException When the amount is not positive.
     */
    public static function fixed(int $minorUnits): self
    {
        if ($minorUnits < 1) {
            throw InvalidValueException::because(
                'Coupon fixed amount',
                'must be a positive amount',
                (string) $minorUnits
            );
        }

        return new self(DiscountType::Fixed, $minorUnits);
    }

    /**
     * Rebuilds from stored values without re-validating — a stored row was
     * validated on the way in, and re-checking on the way out would make a
     * historical row unloadable the day a rule tightens. Repository mapper only.
     *
     * @internal
     */
    public static function reconstitute(DiscountType $type, int $value): self
    {
        return new self($type, $value);
    }

    public function isPercentage(): bool
    {
        return DiscountType::Percentage === $this->type;
    }

    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->value === $other->value;
    }
}
