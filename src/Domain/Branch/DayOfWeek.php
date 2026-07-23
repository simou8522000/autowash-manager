<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch;

use DateTimeInterface;

/**
 * A day of the week.
 *
 * Backed by the ISO-8601 numbering (Monday = 1 … Sunday = 7) that PHP's
 * DateTimeInterface::format('N') returns, so conversion from a date is direct
 * and needs no lookup table to get wrong.
 *
 * ISO numbering rather than PHP's `w` (Sunday = 0) because the latter puts the
 * week boundary in a different place from the standard the rest of the system
 * uses, and mixing the two is a classic off-by-one that silently shifts a whole
 * schedule by a day.
 *
 * Note this is a calendar concept, not a business one: nothing here assumes
 * Monday starts the working week. Regions where the weekend falls on
 * Friday–Saturday are expressed by which days carry operating hours, not by
 * renumbering.
 */
enum DayOfWeek: int
{
    case Monday    = 1;
    case Tuesday   = 2;
    case Wednesday = 3;
    case Thursday  = 4;
    case Friday    = 5;
    case Saturday  = 6;
    case Sunday    = 7;

    /**
     * Derives the day from a date, in whatever timezone that date carries.
     *
     * The caller is responsible for having converted to the branch's local
     * timezone first — a UTC instant near midnight falls on a different day
     * depending on the region.
     */
    public static function fromDate(DateTimeInterface $date): self
    {
        return self::from((int) $date->format('N'));
    }

    /**
     * The preceding day, wrapping Monday back to Sunday.
     *
     * Needed when resolving overnight shifts: a Friday 22:00–02:00 shift means
     * Saturday 01:00 is covered by Friday's entry, not Saturday's.
     */
    public function previous(): self
    {
        return self::from(1 === $this->value ? 7 : $this->value - 1);
    }

    public function next(): self
    {
        return self::from(7 === $this->value ? 1 : $this->value + 1);
    }

    /**
     * Stable lowercase key used for persistence.
     *
     * A name rather than a number, so a stored schedule stays readable in the
     * database and survives any future change to the numbering.
     */
    public function key(): string
    {
        return strtolower($this->name);
    }

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        return self::cases();
    }
}
