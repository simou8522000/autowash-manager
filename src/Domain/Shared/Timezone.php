<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Shared;

use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use DateTimeZone;

/**
 * An IANA timezone identifier, such as "Asia/Riyadh".
 *
 * Fixed UTC offsets are rejected outright, and that rejection is the entire
 * reason this class exists rather than a plain string column.
 *
 * An offset such as "+03:00" cannot express daylight saving. A branch stored
 * with an offset is correct for part of the year and silently wrong for the
 * rest: every appointment shifts by an hour twice a year, without any error,
 * and the operator discovers it when a customer arrives at the wrong time. An
 * IANA identifier carries the region's full transition history, so the
 * conversion is right on both sides of every transition.
 *
 * Validated against PHP's own timezone database rather than a pattern, because
 * the set of valid identifiers changes as countries change their rules.
 */
final readonly class Timezone
{
    private function __construct(
        public string $identifier,
    ) {
    }

    /**
     * @throws InvalidValueException When the identifier is not a known IANA zone.
     */
    public static function fromString(string $identifier): self
    {
        $trimmed = trim($identifier);

        if ('' === $trimmed) {
            throw InvalidValueException::because('Timezone', 'must not be empty');
        }

        // Reject fixed offsets explicitly so the error explains the real problem
        // rather than merely saying "unknown timezone".
        $isNumericOffset = preg_match('/^[+-]\d{1,2}(:?\d{2})?$/', $trimmed) === 1;
        $isNamedOffset   = preg_match('/^(GMT|UTC)[+-]\d/i', $trimmed) === 1;

        if ($isNumericOffset || $isNamedOffset) {
            throw InvalidValueException::because(
                'Timezone',
                'must be an IANA identifier such as "Asia/Riyadh", not a fixed UTC offset. '
                . 'An offset cannot represent daylight saving transitions',
                $identifier
            );
        }

        if (!in_array($trimmed, self::identifiers(), true)) {
            throw InvalidValueException::because(
                'Timezone',
                'is not a recognised IANA timezone identifier',
                $identifier
            );
        }

        return new self($trimmed);
    }

    public static function utc(): self
    {
        return new self('UTC');
    }

    public function toDateTimeZone(): DateTimeZone
    {
        return new DateTimeZone($this->identifier);
    }

    public function equals(self $other): bool
    {
        return $this->identifier === $other->identifier;
    }

    public function __toString(): string
    {
        return $this->identifier;
    }

    /**
     * The full identifier list, resolved once per request.
     *
     * @return list<string>
     */
    private static function identifiers(): array
    {
        /** @var list<string>|null $cache */
        static $cache = null;

        if (null === $cache) {
            $cache = DateTimeZone::listIdentifiers(DateTimeZone::ALL);
        }

        return $cache;
    }
}
