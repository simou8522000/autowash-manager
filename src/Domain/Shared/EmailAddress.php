<?php

declare(strict_types=1);

namespace AutoWash\Manager\Domain\Shared;

use AutoWash\Manager\Domain\Shared\Exception\InvalidValueException;

/**
 * An email address.
 *
 * Validated with filter_var rather than WordPress's is_email(), because Domain
 * must run with WordPress unloaded (ARCHITECTURE.md §7). The two agree on
 * essentially everything a customer will ever type.
 *
 * The local part is left case-sensitive per RFC 5321 while the domain is
 * lowercased. In practice no mail provider treats the local part as
 * case-sensitive, but silently altering the address a customer gave us is not
 * ours to do — and the domain half is unambiguously case-insensitive, so
 * normalising it makes comparison reliable.
 */
final readonly class EmailAddress
{
    private const MAX_LENGTH = 254;

    private function __construct(
        public string $value,
    ) {
    }

    /**
     * @throws InvalidValueException
     */
    public static function fromString(string $email): self
    {
        $trimmed = trim($email);

        if ('' === $trimmed) {
            throw InvalidValueException::because('Email address', 'must not be empty');
        }

        if (strlen($trimmed) > self::MAX_LENGTH) {
            throw InvalidValueException::because(
                'Email address',
                sprintf('must not exceed %d characters', self::MAX_LENGTH)
            );
        }

        $atPosition = strrpos($trimmed, '@');

        if (false === $atPosition) {
            throw InvalidValueException::because('Email address', 'must contain "@"', $email);
        }

        $normalised = substr($trimmed, 0, $atPosition)
            . '@'
            . strtolower(substr($trimmed, $atPosition + 1));

        if (false === filter_var($normalised, FILTER_VALIDATE_EMAIL)) {
            throw InvalidValueException::because('Email address', 'is not a valid address', $email);
        }

        return new self($normalised);
    }

    /**
     * Builds from optional input, returning null for an empty value.
     *
     * Email is optional for a walk-in customer who only gives a phone number.
     * This keeps that decision in one place rather than repeating an
     * empty-check at every call site.
     *
     * @throws InvalidValueException When a non-empty value is present but invalid.
     */
    public static function fromNullable(?string $email): ?self
    {
        if (null === $email || '' === trim($email)) {
            return null;
        }

        return self::fromString($email);
    }

    public function domain(): string
    {
        return substr($this->value, strrpos($this->value, '@') + 1);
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
