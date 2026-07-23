<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking;

use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;

/**
 * A single service on a booking. Child entity of the Booking aggregate.
 *
 * DELIBERATELY LIGHTWEIGHT (no BookingLineId). A line has no identity of its own
 * and is never referenced from outside its booking; it is created, replaced and
 * discarded only through the aggregate. Introducing an id would be identity a
 * business requirement has not yet asked for, so it is not introduced.
 *
 * SNAPSHOTS, NOT LIVE POINTERS. serviceId is a soft reference to the catalogue
 * service the line came from — an integer the caller supplies, with no enforced
 * foreign key, because the Catalogue module does not exist yet. The name, unit
 * price and duration are copied at booking time and never change afterwards, so a
 * later edit to the catalogue's price or duration cannot alter a booking already
 * taken. This historical accuracy is the whole reason snapshots exist.
 *
 * Immutable: a change to a booking's line-up replaces the whole list rather than
 * mutating a line in place, so there is no setter here.
 */
final class BookingLine
{
    private const MAX_NAME_LENGTH = 150;

    private function __construct(
        private readonly int $serviceId,
        private readonly string $name,
        private readonly Money $unitPrice,
        private readonly int $durationMinutes,
        private readonly int $quantity,
    ) {
    }

    /**
     * @throws InvalidValueException When any field is out of range.
     */
    public static function create(
        int $serviceId,
        string $name,
        Money $unitPrice,
        int $durationMinutes,
        int $quantity,
    ): self {
        if ($serviceId < 1) {
            throw InvalidValueException::because(
                'Booking line service',
                'must reference a positive service id',
                (string) $serviceId
            );
        }

        $cleanName = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        if ('' === $cleanName) {
            throw InvalidValueException::because('Booking line name', 'must not be empty');
        }

        $cleanName = mb_substr($cleanName, 0, self::MAX_NAME_LENGTH);

        if ($unitPrice->isNegative()) {
            throw InvalidValueException::because(
                'Booking line price',
                'must not be negative',
                $unitPrice->toDecimalString()
            );
        }

        if ($durationMinutes < 1) {
            throw InvalidValueException::because(
                'Booking line duration',
                'must be at least one minute',
                (string) $durationMinutes
            );
        }

        if ($quantity < 1) {
            throw InvalidValueException::because(
                'Booking line quantity',
                'must be at least one',
                (string) $quantity
            );
        }

        return new self($serviceId, $cleanName, $unitPrice, $durationMinutes, $quantity);
    }

    public function serviceId(): int
    {
        return $this->serviceId;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function unitPrice(): Money
    {
        return $this->unitPrice;
    }

    public function durationMinutes(): int
    {
        return $this->durationMinutes;
    }

    public function quantity(): int
    {
        return $this->quantity;
    }

    public function currency(): Currency
    {
        return $this->unitPrice->currency;
    }

    /**
     * The time this line consumes: per-unit duration times quantity.
     */
    public function totalDurationMinutes(): int
    {
        return $this->durationMinutes * $this->quantity;
    }

    /**
     * The money this line contributes: unit price times quantity.
     */
    public function total(): Money
    {
        return $this->unitPrice->multiply($this->quantity);
    }

    public function equals(self $other): bool
    {
        return $this->serviceId === $other->serviceId
            && $this->name === $other->name
            && $this->durationMinutes === $other->durationMinutes
            && $this->quantity === $other->quantity
            && $this->unitPrice->equals($other->unitPrice);
    }
}
