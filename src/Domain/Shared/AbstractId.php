<?php

declare(strict_types=1);

namespace AutoWash\Manager\Domain\Shared;

use AutoWash\Manager\Domain\Shared\Exception\InvalidValueException;

/**
 * Base for typed entity identifiers.
 *
 * Every identifier in the domain is a distinct type — BranchId, CustomerId,
 * VehicleId — rather than a bare int.
 *
 * The reason is the bug class this eliminates. With plain integers, every
 * identifier looks identical to the type system, so
 * `$repository->find($customerId, $vehicleId)` called with its arguments
 * transposed passes static analysis, passes code review, and returns the wrong
 * record. In a booking system that is not a crash — it is a customer seeing
 * someone else's vehicle, or a booking attached to the wrong account. Silent,
 * plausible, and very hard to trace back.
 *
 * With typed identifiers the same mistake is a type error caught by PHPStan
 * before the code is committed.
 *
 * Identifiers are positive integers because they map to AUTO_INCREMENT primary
 * keys. Zero is rejected rather than treated as "unsaved": an entity that has
 * not been persisted holds `null`, which is unambiguous, instead of a magic
 * value that compares equal to a real key under loose comparison.
 */
abstract readonly class AbstractId
{
    final private function __construct(
        public int $value,
    ) {
    }

    /**
     * @throws InvalidValueException When the value is not a positive integer.
     */
    final public static function fromInt(int $value): static
    {
        if ($value < 1) {
            throw InvalidValueException::because(
                static::label(),
                'must be a positive integer',
                (string) $value
            );
        }

        return new static($value);
    }

    /**
     * Builds from a database value, which arrives as a string from wpdb.
     *
     * @throws InvalidValueException
     */
    final public static function fromScalar(int|string $value): static
    {
        if (is_string($value) && preg_match('/^\d+$/', trim($value)) !== 1) {
            throw InvalidValueException::because(
                static::label(),
                'must be a whole number',
                $value
            );
        }

        return static::fromInt((int) $value);
    }

    /**
     * Builds from an optional value, returning null when absent.
     *
     * @throws InvalidValueException When a present value is invalid.
     */
    final public static function fromNullable(int|string|null $value): ?static
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return static::fromScalar($value);
    }

    /**
     * Human-readable type name, used in error messages.
     *
     * Overridden by subclasses so a failure says "Customer ID must be a
     * positive integer" rather than naming the class.
     */
    protected static function label(): string
    {
        return 'Identifier';
    }

    /**
     * Compares by value AND type.
     *
     * The type check is the point: a CustomerId and a VehicleId that happen to
     * share the number 7 are not the same thing, and must never compare equal.
     */
    final public function equals(self $other): bool
    {
        return static::class === $other::class && $this->value === $other->value;
    }

    final public function toInt(): int
    {
        return $this->value;
    }

    final public function __toString(): string
    {
        return (string) $this->value;
    }
}
