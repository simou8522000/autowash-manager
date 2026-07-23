<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch;

use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Timezone;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A branch's recurring weekly opening pattern.
 *
 * Holds zero or more OperatingHours per day. A day with none is closed, which
 * is why "closed on Friday" needs no flag — the absence of a period is the
 * statement.
 *
 * This value object is where the split-shift and overnight support actually
 * lives, and it is deliberately kept free of any storage concern. It does not
 * know that Infrastructure persists it as JSON, and it never will: the Domain
 * must not know JSON exists. The serializer reads this object through its
 * public accessors only.
 */
final readonly class WeeklySchedule
{
    /**
     * Periods keyed by DayOfWeek value, each list ordered by opening time.
     *
     * @var array<int, list<OperatingHours>>
     */
    private array $periods;

    /**
     * @param array<int, list<OperatingHours>> $periods
     */
    private function __construct(array $periods)
    {
        $this->periods = $periods;
    }

    /**
     * A schedule with every day closed.
     *
     * The correct default for a newly created branch: an operator must state
     * their hours deliberately. Defaulting to "open 09:00–17:00 every day"
     * would let a branch accept bookings for times it is not staffed.
     */
    public static function closed(): self
    {
        return new self([]);
    }

    /**
     * Builds a schedule from day-to-periods pairs.
     *
     * @param array<int, list<OperatingHours>> $periods Keyed by DayOfWeek->value.
     *
     * @throws InvalidValueException When a day's periods overlap.
     */
    public static function fromPeriods(array $periods): self
    {
        $normalised = [];

        foreach ($periods as $dayValue => $dayPeriods) {
            $day = DayOfWeek::from($dayValue);

            if ($dayPeriods === []) {
                continue;
            }

            self::assertNoOverlap($day, $dayPeriods);

            // Order by opening time so persistence and comparison are stable.
            usort(
                $dayPeriods,
                static fn (OperatingHours $a, OperatingHours $b): int
                    => $a->opensAt->minutes <=> $b->opensAt->minutes
            );

            $normalised[$day->value] = array_values($dayPeriods);
        }

        ksort($normalised);

        return new self($normalised);
    }

    /**
     * Returns a copy with one day's periods replaced.
     *
     * @param list<OperatingHours> $dayPeriods Empty list closes the day.
     *
     * @throws InvalidValueException
     */
    public function withDay(DayOfWeek $day, array $dayPeriods): self
    {
        $periods = $this->periods;

        if ($dayPeriods === []) {
            unset($periods[$day->value]);
        } else {
            $periods[$day->value] = $dayPeriods;
        }

        return self::fromPeriods($periods);
    }

    /**
     * The periods for a day, ordered by opening time. Empty means closed.
     *
     * @return list<OperatingHours>
     */
    public function forDay(DayOfWeek $day): array
    {
        return $this->periods[$day->value] ?? [];
    }

    public function isClosedOn(DayOfWeek $day): bool
    {
        return $this->forDay($day) === [];
    }

    public function isNeverOpen(): bool
    {
        return $this->periods === [];
    }

    /**
     * Every day that carries at least one period, in calendar order.
     *
     * The serializer's only entry point into the structure.
     *
     * @return array<int, list<OperatingHours>> Keyed by DayOfWeek->value.
     */
    public function toDayMap(): array
    {
        return $this->periods;
    }

    /**
     * Whether the branch is open at a given instant.
     *
     * The instant is UTC; the schedule is local. Conversion happens here, using
     * the branch's IANA timezone, so daylight saving is handled by PHP's
     * timezone database rather than by arithmetic that would be wrong for half
     * the year.
     *
     * Both the local day and the PRECEDING day are consulted, because an
     * overnight period belongs to the day it starts on: at 01:00 on Saturday the
     * branch may be open under Friday's 22:00–02:00 entry.
     */
    public function isOpenAt(DateTimeImmutable $instant, Timezone $timezone): bool
    {
        $local = $instant->setTimezone($timezone->toDateTimeZone());

        $day  = DayOfWeek::fromDate($local);
        $time = TimeOfDay::fromHoursAndMinutes(
            (int) $local->format('G'),
            (int) $local->format('i')
        );

        foreach ($this->forDay($day) as $period) {
            if ($period->covers($time)) {
                return true;
            }
        }

        foreach ($this->forDay($day->previous()) as $period) {
            if ($period->coversOnNextDay($time)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Convenience for callers holding a local wall-clock time already.
     */
    public function isOpenOnDayAt(DayOfWeek $day, TimeOfDay $time): bool
    {
        foreach ($this->forDay($day) as $period) {
            if ($period->covers($time)) {
                return true;
            }
        }

        foreach ($this->forDay($day->previous()) as $period) {
            if ($period->coversOnNextDay($time)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Total open minutes across the week. Useful for capacity reporting.
     */
    public function weeklyOpenMinutes(): int
    {
        $total = 0;

        foreach ($this->periods as $dayPeriods) {
            foreach ($dayPeriods as $period) {
                $total += $period->durationInMinutes();
            }
        }

        return $total;
    }

    public function equals(self $other): bool
    {
        if (array_keys($this->periods) !== array_keys($other->periods)) {
            return false;
        }

        foreach ($this->periods as $dayValue => $dayPeriods) {
            $otherPeriods = $other->periods[$dayValue];

            if (count($dayPeriods) !== count($otherPeriods)) {
                return false;
            }

            foreach ($dayPeriods as $index => $period) {
                if (!$period->equals($otherPeriods[$index])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param list<OperatingHours> $dayPeriods
     *
     * @throws InvalidValueException
     */
    private static function assertNoOverlap(DayOfWeek $day, array $dayPeriods): void
    {
        $count = count($dayPeriods);

        for ($i = 0; $i < $count; ++$i) {
            for ($j = $i + 1; $j < $count; ++$j) {
                if ($dayPeriods[$i]->overlaps($dayPeriods[$j])) {
                    throw InvalidValueException::because(
                        'Weekly schedule',
                        sprintf(
                            'periods on %s overlap: %s and %s',
                            $day->name,
                            (string) $dayPeriods[$i],
                            (string) $dayPeriods[$j]
                        )
                    );
                }
            }
        }
    }

    /**
     * Convenience factory for the common "same hours every listed day" case.
     *
     * @param list<DayOfWeek> $days
     *
     * @throws InvalidValueException
     */
    public static function sameHoursOn(array $days, OperatingHours ...$hours): self
    {
        if ($hours === []) {
            throw InvalidValueException::because(
                'Weekly schedule',
                'requires at least one operating period'
            );
        }

        $periods = [];

        foreach ($days as $day) {
            $periods[$day->value] = array_values($hours);
        }

        return self::fromPeriods($periods);
    }

    /**
     * As isOpenAt(), but taking a pre-built DateTimeZone.
     *
     * Availability calculation checks hundreds of candidate slots in a loop;
     * constructing a DateTimeZone for each is measurable waste. The caller
     * builds it once from the branch's Timezone and passes it in.
     */
    public function isOpenAtInZone(DateTimeImmutable $instant, DateTimeZone $zone): bool
    {
        $local = $instant->setTimezone($zone);

        return $this->isOpenOnDayAt(
            DayOfWeek::fromDate($local),
            TimeOfDay::fromHoursAndMinutes((int) $local->format('G'), (int) $local->format('i'))
        );
    }
}
