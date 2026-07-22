<?php

declare(strict_types=1);

namespace AutoWash\Manager\Domain\Shared;

use AutoWash\Manager\Domain\Shared\Exception\InvalidValueException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A half-open interval in time: [start, end).
 *
 * HALF-OPEN IS THE WHOLE POINT. The end instant is excluded, so a wash bay
 * booked 09:00–10:00 and another booked 10:00–11:00 do not overlap. With a
 * closed interval they would share the 10:00 boundary and the availability
 * checker would refuse the second booking — a bug that presents to the operator
 * as "the system says we are full when we are not", and which is very easy to
 * introduce and very annoying to diagnose.
 *
 * Always UTC (ARCHITECTURE.md §10.5). Any input carrying another timezone is
 * converted on construction rather than rejected, so a caller cannot
 * accidentally compare a local time against a stored UTC one.
 */
final readonly class DateRange
{
    private function __construct(
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
    ) {
    }

    /**
     * @throws InvalidValueException When the end is not after the start.
     */
    public static function between(DateTimeImmutable $start, DateTimeImmutable $end): self
    {
        $utc      = new DateTimeZone('UTC');
        $utcStart = $start->setTimezone($utc);
        $utcEnd   = $end->setTimezone($utc);

        if ($utcEnd <= $utcStart) {
            throw InvalidValueException::because(
                'Date range',
                'end must be strictly after start',
                $utcStart->format(DATE_ATOM) . ' to ' . $utcEnd->format(DATE_ATOM)
            );
        }

        return new self($utcStart, $utcEnd);
    }

    /**
     * Builds a range from a start instant and a duration in minutes.
     *
     * The common case for a booking: a slot time plus the service duration.
     *
     * @throws InvalidValueException When the duration is not positive.
     */
    public static function fromDuration(DateTimeImmutable $start, int $minutes): self
    {
        if ($minutes < 1) {
            throw InvalidValueException::because(
                'Date range duration',
                'must be at least one minute',
                (string) $minutes
            );
        }

        return self::between($start, $start->modify(sprintf('+%d minutes', $minutes)));
    }

    /**
     * Whether this range shares any instant with another.
     *
     * Half-open semantics: touching ranges do not overlap.
     */
    public function overlaps(self $other): bool
    {
        return $this->start < $other->end && $other->start < $this->end;
    }

    /**
     * Whether an instant falls inside the range. The end is excluded.
     */
    public function contains(DateTimeImmutable $moment): bool
    {
        $utc = $moment->setTimezone(new DateTimeZone('UTC'));

        return $utc >= $this->start && $utc < $this->end;
    }

    /**
     * Whether this range lies entirely within another.
     */
    public function isWithin(self $other): bool
    {
        return $this->start >= $other->start && $this->end <= $other->end;
    }

    public function durationInMinutes(): int
    {
        return intdiv($this->end->getTimestamp() - $this->start->getTimestamp(), 60);
    }

    public function equals(self $other): bool
    {
        return $this->start->getTimestamp() === $other->start->getTimestamp()
            && $this->end->getTimestamp() === $other->end->getTimestamp();
    }

    /**
     * ISO-8601 interval, for logs and API payloads.
     */
    public function __toString(): string
    {
        return $this->start->format(DATE_ATOM) . '/' . $this->end->format(DATE_ATOM);
    }
}
