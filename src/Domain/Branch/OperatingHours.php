<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch;

use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * A single continuous period during which a branch is open.
 *
 * One day may hold several of these. That is what makes split shifts work —
 * 07:00–12:00 and 16:00–22:00 are two OperatingHours on the same day, not a
 * special case anywhere in the model.
 *
 * OVERNIGHT PERIODS. When the closing time is at or before the opening time the
 * period crosses midnight: 22:00–02:00 means 22:00 today until 02:00 tomorrow.
 * This is not an edge case to be defended against — 24-hour and late-night
 * washes are ordinary businesses. Treating it as invalid would force an
 * operator to split the entry across two days, which then breaks the moment
 * they change their hours.
 *
 * The 24-hour case is expressed as 00:00–24:00 and is not "crossing".
 */
final readonly class OperatingHours
{
    private function __construct(
        public TimeOfDay $opensAt,
        public TimeOfDay $closesAt,
    ) {
    }

    /**
     * @throws InvalidValueException When the period has zero length.
     */
    public static function between(TimeOfDay $opensAt, TimeOfDay $closesAt): self
    {
        if ($opensAt->equals($closesAt)) {
            throw InvalidValueException::because(
                'Operating hours',
                'opening and closing time must differ; a zero-length period is not a shift',
                $opensAt->toString()
            );
        }

        if ($opensAt->minutes === TimeOfDay::MINUTES_PER_DAY) {
            throw InvalidValueException::because(
                'Operating hours',
                'cannot open at 24:00, which is the end-of-day boundary'
            );
        }

        return new self($opensAt, $closesAt);
    }

    /**
     * @throws InvalidValueException
     */
    public static function fromStrings(string $opensAt, string $closesAt): self
    {
        return self::between(TimeOfDay::fromString($opensAt), TimeOfDay::fromString($closesAt));
    }

    /**
     * Open continuously for the whole day.
     */
    public static function allDay(): self
    {
        return new self(TimeOfDay::midnight(), TimeOfDay::endOfDay());
    }

    /**
     * Whether this period runs past midnight into the following day.
     */
    public function crossesMidnight(): bool
    {
        return $this->closesAt->minutes < $this->opensAt->minutes;
    }

    public function isAllDay(): bool
    {
        return 0 === $this->opensAt->minutes
            && TimeOfDay::MINUTES_PER_DAY === $this->closesAt->minutes;
    }

    /**
     * Whether a local time falls inside this period, treating it as starting on
     * the same day.
     *
     * Half-open, like DateRange: the closing minute is excluded, so a period
     * ending at 12:00 and another starting at 12:00 do not both claim 12:00.
     */
    public function covers(TimeOfDay $time): bool
    {
        if ($this->crossesMidnight()) {
            // 22:00–02:00 covers 22:00–24:00 on this day.
            return $time->isAtOrAfter($this->opensAt);
        }

        return $time->isAtOrAfter($this->opensAt) && $time->isBefore($this->closesAt);
    }

    /**
     * Whether the spill-over of this period covers a time on the FOLLOWING day.
     *
     * Only an overnight period spills. 22:00–02:00 covers 01:00 tomorrow, so
     * resolving "is the branch open now?" must also consult yesterday's entries.
     */
    public function coversOnNextDay(TimeOfDay $time): bool
    {
        return $this->crossesMidnight() && $time->isBefore($this->closesAt);
    }

    /**
     * Whether two periods on the same day overlap.
     *
     * Used to reject a schedule where an operator has entered contradictory
     * shifts. Overnight periods are compared on their same-day portion only,
     * which is sufficient because a day cannot hold two overnight periods
     * without them overlapping in the evening as well.
     */
    public function overlaps(self $other): bool
    {
        $thisEnd  = $this->crossesMidnight() ? TimeOfDay::MINUTES_PER_DAY : $this->closesAt->minutes;
        $otherEnd = $other->crossesMidnight() ? TimeOfDay::MINUTES_PER_DAY : $other->closesAt->minutes;

        return $this->opensAt->minutes < $otherEnd && $other->opensAt->minutes < $thisEnd;
    }

    /**
     * Length in minutes, accounting for a midnight crossing.
     */
    public function durationInMinutes(): int
    {
        if ($this->crossesMidnight()) {
            return TimeOfDay::MINUTES_PER_DAY - $this->opensAt->minutes + $this->closesAt->minutes;
        }

        return $this->closesAt->minutes - $this->opensAt->minutes;
    }

    public function equals(self $other): bool
    {
        return $this->opensAt->equals($other->opensAt)
            && $this->closesAt->equals($other->closesAt);
    }

    public function __toString(): string
    {
        return $this->opensAt->toString() . '-' . $this->closesAt->toString();
    }
}
