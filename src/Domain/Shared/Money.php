<?php

declare(strict_types=1);

namespace AutoWash\Manager\Domain\Shared;

use AutoWash\Manager\Domain\Shared\Exception\InvalidValueException;

/**
 * A monetary amount, stored as an integer number of minor units.
 *
 * ARCHITECTURE.md §10.5 fixes the representation: integer minor units, never
 * float. The reason is not pedantry. Binary floating point cannot represent 0.10
 * exactly, so `0.1 + 0.2 !== 0.3` in PHP as in every IEEE-754 language. In a
 * booking total assembled from several line items with tax and a discount, the
 * error accumulates and a report eventually disagrees with the till by a few
 * cents. An operator who cannot reconcile their own takings stops trusting the
 * software, and no feature wins that trust back.
 *
 * Every instance carries its Currency (ADR-016 review decision). Arithmetic
 * across mismatched currencies throws rather than silently producing a
 * meaningless number.
 *
 * Immutable: every operation returns a new instance.
 */
final readonly class Money
{
    private function __construct(
        public int $minorUnits,
        public Currency $currency,
    ) {
    }

    /**
     * Builds from a raw minor-unit amount: 2550 USD cents = $25.50.
     */
    public static function fromMinorUnits(int $minorUnits, Currency $currency): self
    {
        return new self($minorUnits, $currency);
    }

    public static function zero(Currency $currency): self
    {
        return new self(0, $currency);
    }

    /**
     * Parses a decimal string such as "25.50" into minor units.
     *
     * Takes a string, not a float, and parses it digit by digit. Accepting a
     * float here would reintroduce exactly the imprecision this class exists to
     * prevent: by the time `25.50` has been through a float parameter, the value
     * may already be 25.499999999999996.
     *
     * More decimal places than the currency allows is an error rather than a
     * silent rounding, because silently discarding a digit from a price is the
     * kind of bug that is only noticed in an invoice dispute.
     *
     * @throws InvalidValueException
     */
    public static function fromDecimalString(string $amount, Currency $currency): self
    {
        $trimmed = trim($amount);

        if (preg_match('/^(?<sign>[+-]?)(?<whole>\d+)(?:\.(?<fraction>\d+))?$/', $trimmed, $m) !== 1) {
            throw InvalidValueException::because(
                'Money amount',
                'must be a decimal number such as "25.50"',
                $amount
            );
        }

        $fraction = $m['fraction'] ?? '';
        $exponent = $currency->exponent;

        if (strlen($fraction) > $exponent) {
            throw InvalidValueException::because(
                'Money amount',
                sprintf(
                    '%s allows at most %d decimal place(s), %d given',
                    $currency->code,
                    $exponent,
                    strlen($fraction)
                ),
                $amount
            );
        }

        $padded = str_pad($fraction, $exponent, '0');
        $minor  = (int) $m['whole'] * $currency->subunits() + (int) ($padded === '' ? '0' : $padded);

        return new self('-' === $m['sign'] ? -$minor : $minor, $currency);
    }

    /**
     * @throws InvalidValueException When currencies differ.
     */
    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minorUnits + $other->minorUnits, $this->currency);
    }

    /**
     * @throws InvalidValueException When currencies differ.
     */
    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minorUnits - $other->minorUnits, $this->currency);
    }

    /**
     * Multiplies by a scalar, rounding half away from zero.
     *
     * Half away from zero (rather than PHP's default banker's rounding) is the
     * convention customers expect from a price: 2.5 becomes 3, and -2.5 becomes
     * -3. Consistency with the printed receipt matters more here than
     * statistical neutrality.
     */
    public function multiply(int|float $factor): self
    {
        $result = (float) $this->minorUnits * $factor;

        return new self((int) round($result, 0, PHP_ROUND_HALF_UP), $this->currency);
    }

    /**
     * Splits the amount across the given ratios without losing a single unit.
     *
     * The classic money-allocation problem: 10.00 split three ways is 3.33 each,
     * which totals 9.99. The missing unit has to go somewhere, and "somewhere"
     * must be deterministic or the books do not balance.
     *
     * Remainders are distributed one minor unit at a time to the earliest
     * entries, so the sum of the parts always equals the original exactly.
     *
     * @param list<int|float> $ratios
     *
     * @return list<self>
     *
     * @throws InvalidValueException When ratios are empty, negative, or sum to zero.
     */
    public function allocate(array $ratios): array
    {
        if ($ratios === []) {
            throw InvalidValueException::because('Money allocation', 'requires at least one ratio');
        }

        $total = 0.0;

        foreach ($ratios as $ratio) {
            if ($ratio < 0) {
                throw InvalidValueException::because('Money allocation', 'ratios must not be negative');
            }

            $total += (float) $ratio;
        }

        if ($total <= 0.0) {
            throw InvalidValueException::because('Money allocation', 'ratios must sum to more than zero');
        }

        $shares    = [];
        $remainder = $this->minorUnits;

        foreach ($ratios as $ratio) {
            // Truncate toward zero so the remainder is always distributable.
            $share       = (int) ($this->minorUnits * (float) $ratio / $total);
            $shares[]    = $share;
            $remainder  -= $share;
        }

        $step  = $remainder >= 0 ? 1 : -1;
        $index = 0;
        $count = count($shares);

        while (0 !== $remainder && $count > 0) {
            $shares[$index % $count] += $step;
            $remainder              -= $step;
            ++$index;
        }

        return array_map(
            fn (int $minor): self => new self($minor, $this->currency),
            $shares
        );
    }

    public function isZero(): bool
    {
        return 0 === $this->minorUnits;
    }

    public function isPositive(): bool
    {
        return $this->minorUnits > 0;
    }

    public function isNegative(): bool
    {
        return $this->minorUnits < 0;
    }

    /**
     * @return int -1, 0 or 1
     *
     * @throws InvalidValueException When currencies differ.
     */
    public function compareTo(self $other): int
    {
        $this->assertSameCurrency($other);

        return $this->minorUnits <=> $other->minorUnits;
    }

    public function greaterThan(self $other): bool
    {
        return $this->compareTo($other) > 0;
    }

    public function lessThan(self $other): bool
    {
        return $this->compareTo($other) < 0;
    }

    public function equals(self $other): bool
    {
        return $this->minorUnits === $other->minorUnits
            && $this->currency->equals($other->currency);
    }

    /**
     * Renders the amount as a plain decimal string: "25.50", "-3.00", "1000".
     *
     * Deliberately NOT localised formatting. Currency symbols, thousands
     * separators and symbol placement are presentation concerns that depend on
     * the viewer's locale, and Domain has no business knowing about locales.
     * This output is for storage, APIs and tests.
     */
    public function toDecimalString(): string
    {
        $exponent = $this->currency->exponent;

        if (0 === $exponent) {
            return (string) $this->minorUnits;
        }

        $negative = $this->minorUnits < 0;
        $absolute = abs($this->minorUnits);
        $subunits = $this->currency->subunits();

        $whole    = intdiv($absolute, $subunits);
        $fraction = str_pad((string) ($absolute % $subunits), $exponent, '0', STR_PAD_LEFT);

        return ($negative ? '-' : '') . $whole . '.' . $fraction;
    }

    /**
     * @throws InvalidValueException
     */
    private function assertSameCurrency(self $other): void
    {
        if (!$this->currency->equals($other->currency)) {
            throw InvalidValueException::currencyMismatch(
                $this->currency->code,
                $other->currency->code
            );
        }
    }
}
