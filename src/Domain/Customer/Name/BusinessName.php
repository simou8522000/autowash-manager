<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Customer\Name;

use AutoWashManager\Domain\Customer\CustomerType;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * The name of a business customer: a single company name.
 *
 * Kept as its own type rather than a special case of a person name, so that
 * when invoicing and VAT arrive a business can grow legal-entity fields
 * (registration number, tax ID, billing entity) without disturbing the person
 * model or vice versa.
 */
final readonly class BusinessName implements CustomerName
{
    private const MAX_LENGTH = 191;

    private function __construct(
        public string $companyName,
    ) {
    }

    /**
     * @throws InvalidValueException
     */
    public static function of(string $companyName): self
    {
        $name = trim(preg_replace('/\s+/u', ' ', $companyName) ?? '');

        if ('' === $name) {
            throw InvalidValueException::because('Company name', 'must not be empty');
        }

        if (mb_strlen($name) > self::MAX_LENGTH) {
            throw InvalidValueException::because(
                'Company name',
                sprintf('must not exceed %d characters', self::MAX_LENGTH)
            );
        }

        return new self($name);
    }

    public function displayName(): string
    {
        return $this->companyName;
    }

    public function type(): CustomerType
    {
        return CustomerType::Business;
    }

    public function equals(CustomerName $other): bool
    {
        return $other instanceof self && $this->companyName === $other->companyName;
    }
}
