<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking;

use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * The human-facing reference for a booking, e.g. "BK-000123".
 *
 * This is a business lookup key, not identity — identity is BookingId. A customer
 * quotes the reference on the phone; staff search by it; it appears on a printed
 * ticket. Because it is read aloud and typed, it is normalised to uppercase and
 * constrained to an unambiguous character set.
 *
 * WHAT THIS VALUE OBJECT DOES AND DOES NOT OWN. It guarantees a reference is
 * structurally well-formed: non-empty, within a sane length, and composed only of
 * letters, digits and hyphens. It deliberately does NOT fix a specific format
 * (the "BK-" prefix, a zero-padded sequence, a random token). That choice —
 * sequential vs. random, per-branch numbering, prefix — belongs to the generator
 * implementation in Infrastructure, behind BookingReferenceGeneratorInterface.
 * Keeping the format out of the value object lets that decision change without a
 * data migration, while the structural guarantee protects every consumer.
 */
final readonly class BookingReference
{
    private const MIN_LENGTH = 3;
    private const MAX_LENGTH = 32;
    private const PATTERN    = '/^[A-Z0-9][A-Z0-9-]*[A-Z0-9]$/';

    private function __construct(
        public string $value,
    ) {
    }

    /**
     * @throws InvalidValueException When the value is empty, too short, too long,
     *                               or contains characters outside [A-Z0-9-].
     */
    public static function fromString(string $value): self
    {
        $normalised = strtoupper(trim($value));

        $length = strlen($normalised);

        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            throw InvalidValueException::because(
                'Booking reference',
                sprintf('must be between %d and %d characters', self::MIN_LENGTH, self::MAX_LENGTH),
                $value
            );
        }

        if (preg_match(self::PATTERN, $normalised) !== 1) {
            throw InvalidValueException::because(
                'Booking reference',
                'must contain only letters, digits and hyphens, and may not start or end with a hyphen',
                $value
            );
        }

        return new self($normalised);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
