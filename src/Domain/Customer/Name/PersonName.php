<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Customer\Name;

use AutoWashManager\Domain\Customer\CustomerType;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * The name of an individual customer.
 *
 * The last name is optional. Requiring both would reject a customer who gives
 * only one name at the counter — a common reality, and mononymous cultures make
 * it a correctness issue, not merely a convenience. The first name must be
 * present, because a name with nothing in it is not a name.
 *
 * displayName() joins the parts in the order they were given. Culture-specific
 * name ordering (family-name-first conventions) is a presentation concern and
 * is deliberately not decided here.
 */
final readonly class PersonName implements CustomerName
{
    private const MAX_PART_LENGTH = 100;

    private function __construct(
        public string $firstName,
        public string $lastName,
    ) {
    }

    /**
     * @throws InvalidValueException
     */
    public static function of(string $firstName, string $lastName = ''): self
    {
        $first = self::normalise($firstName);
        $last  = self::normalise($lastName);

        if ('' === $first) {
            throw InvalidValueException::because('Person name', 'first name must not be empty');
        }

        self::assertLength('First name', $first);
        self::assertLength('Last name', $last);

        return new self($first, $last);
    }

    public function displayName(): string
    {
        return '' === $this->lastName
            ? $this->firstName
            : $this->firstName . ' ' . $this->lastName;
    }

    public function type(): CustomerType
    {
        return CustomerType::Individual;
    }

    public function equals(CustomerName $other): bool
    {
        return $other instanceof self
            && $this->firstName === $other->firstName
            && $this->lastName === $other->lastName;
    }

    private static function normalise(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    /**
     * @throws InvalidValueException
     */
    private static function assertLength(string $label, string $value): void
    {
        if (mb_strlen($value) > self::MAX_PART_LENGTH) {
            throw InvalidValueException::because(
                $label,
                sprintf('must not exceed %d characters', self::MAX_PART_LENGTH)
            );
        }
    }
}
