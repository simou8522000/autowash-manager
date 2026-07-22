<?php

declare(strict_types=1);

namespace AutoWash\Manager\Domain\Vehicle;

use AutoWash\Manager\Domain\Shared\Exception\InvalidValueException;

/**
 * A vehicle registration plate.
 *
 * Two representations are kept deliberately:
 *
 *   display()    what the operator typed, tidied but recognisable ("ABC 1234")
 *   comparable() punctuation and spacing removed, uppercased ("ABC1234")
 *
 * The split exists because plate formatting is inconsistent in the real world.
 * The same car arrives as "ABC-1234", "abc 1234" and "ABC1234" depending on who
 * is at the counter. Matching on the raw string creates a second vehicle record
 * and splits the service history — which is precisely the history a wash
 * business uses to recognise a returning customer. Matching on the comparable
 * form finds the car; showing the display form keeps the receipt readable.
 *
 * No format validation beyond character class and length. Plate formats differ
 * by country and change over time, and Arabic-numeral, Latin and mixed plates
 * are all legitimate. Rejecting a valid plate because it does not match a
 * hard-coded pattern would block a real booking at the counter, which is a far
 * worse failure than accepting an odd-looking one.
 */
final readonly class PlateNumber
{
    private const MAX_LENGTH = 20;
    private const MIN_LENGTH = 1;

    private function __construct(
        private string $display,
        private string $comparable,
    ) {
    }

    /**
     * @throws InvalidValueException
     */
    public static function fromString(string $plate): self
    {
        // Collapse internal whitespace and trim, preserving a single separator.
        $display = trim(preg_replace('/\s+/u', ' ', $plate) ?? '');

        if ('' === $display) {
            throw InvalidValueException::because('Plate number', 'must not be empty');
        }

        if (mb_strlen($display) > self::MAX_LENGTH) {
            throw InvalidValueException::because(
                'Plate number',
                sprintf('must not exceed %d characters', self::MAX_LENGTH),
                $plate
            );
        }

        // Reject control characters and the punctuation used in markup, which
        // have no place on a plate and are the shape of an injection attempt.
        if (preg_match('/[\p{C}<>"\'`;\\\\]/u', $display) === 1) {
            throw InvalidValueException::because(
                'Plate number',
                'contains characters that are not valid on a registration plate',
                $plate
            );
        }

        $comparable = mb_strtoupper(
            preg_replace('/[^\p{L}\p{N}]+/u', '', $display) ?? ''
        );

        if (mb_strlen($comparable) < self::MIN_LENGTH) {
            throw InvalidValueException::because(
                'Plate number',
                'must contain at least one letter or digit',
                $plate
            );
        }

        return new self($display, $comparable);
    }

    /**
     * The operator-facing form, for receipts and screens.
     */
    public function display(): string
    {
        return $this->display;
    }

    /**
     * The normalised form. This is what is indexed and what lookups match on.
     */
    public function comparable(): string
    {
        return $this->comparable;
    }

    /**
     * Two plates are the same vehicle if their comparable forms match, however
     * differently they were typed.
     */
    public function equals(self $other): bool
    {
        return $this->comparable === $other->comparable;
    }

    public function __toString(): string
    {
        return $this->display;
    }
}
