<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch;

use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * A wall-clock time within a single day, held as minutes since midnight.
 *
 * Deliberately NOT a DateTimeImmutable. "Opens at 08:00" is not an instant — it
 * is a recurring local time that means a different UTC moment every day of the
 * year in any region observing daylight saving. Storing it as a date-time would
 * force an arbitrary date to be invented and would silently bake in whichever
 * DST offset applied to that invented date.
 *
 * The range is 0 to 1440 inclusive. 1440 ("24:00") is the end-of-day boundary,
 * which lets a branch open 00:00–24:00 for genuine 24-hour operation without a
 * special case. It is a valid closing time and never a valid opening time.
 */
final readonly class TimeOfDay
{
    public const MINUTES_PER_DAY = 1440;

    private function __construct(
        public int $minutes,
    ) {
    }

    /**
     * @throws InvalidValueException
     */
    public static function fromMinutes(int $minutes): self
    {
        if ($minutes < 0 || $minutes > self::MINUTES_PER_DAY) {
            throw InvalidValueException::because(
                'Time of day',
                sprintf('must be between 0 and %d minutes', self::MINUTES_PER_DAY),
                (string) $minutes
            );
        }

        return new self($minutes);
    }

    /**
     * @throws InvalidValueException
     */
    public static function fromHoursAndMinutes(int $hours, int $minutes): self
    {
        if ($minutes < 0 || $minutes > 59) {
            throw InvalidValueException::because(
                'Time of day',
                'minutes must be between 0 and 59',
                (string) $minutes
            );
        }

        return self::fromMinutes($hours * 60 + $minutes);
    }

    /**
     * Parses "HH:MM", including the "24:00" end-of-day boundary.
     *
     * @throws InvalidValueException
     */
    public static function fromString(string $time): self
    {
        $trimmed = trim($time);

        if (preg_match('/^(\d{1,2}):(\d{2})$/', $trimmed, $m) !== 1) {
            throw InvalidValueException::because(
                'Time of day',
                'must be in HH:MM format',
                $time
            );
        }

        return self::fromHoursAndMinutes((int) $m[1], (int) $m[2]);
    }

    public static function midnight(): self
    {
        return new self(0);
    }

    public static function endOfDay(): self
    {
        return new self(self::MINUTES_PER_DAY);
    }

    public function hours(): int
    {
        return intdiv($this->minutes, 60);
    }

    public function minutesPastHour(): int
    {
        return $this->minutes % 60;
    }

    public function isBefore(self $other): bool
    {
        return $this->minutes < $other->minutes;
    }

    public function isAfter(self $other): bool
    {
        return $this->minutes > $other->minutes;
    }

    public function isAtOrAfter(self $other): bool
    {
        return $this->minutes >= $other->minutes;
    }

    public function equals(self $other): bool
    {
        return $this->minutes === $other->minutes;
    }

    /**
     * Renders "HH:MM", zero-padded. This is the persisted form.
     */
    public function toString(): string
    {
        return sprintf('%02d:%02d', $this->hours(), $this->minutesPastHour());
    }

    public function __toString(): string
    {
        return $this->toString();
    }
}
