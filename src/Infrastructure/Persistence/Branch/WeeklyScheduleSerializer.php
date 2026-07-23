<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Branch;

use AutoWashManager\Domain\Branch\DayOfWeek;
use AutoWashManager\Domain\Branch\OperatingHours;
use AutoWashManager\Domain\Branch\TimeOfDay;
use AutoWashManager\Domain\Branch\WeeklySchedule;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use JsonException;

/**
 * Translates WeeklySchedule to and from its stored JSON form.
 *
 * THIS CLASS IS THE ONLY PLACE IN THE PROJECT THAT KNOWS THE SCHEDULE IS JSON.
 * The Domain does not know, must not know, and gains nothing from knowing.
 * WeeklySchedule is read here through its ordinary public accessors, exactly as
 * any other consumer would.
 *
 * Stored shape, versioned from the first release:
 *
 *     {
 *       "v": 1,
 *       "days": {
 *         "monday":  [ {"open": "07:00", "close": "12:00"},
 *                      {"open": "16:00", "close": "22:00"} ],
 *         "friday":  [ {"open": "22:00", "close": "02:00"} ]
 *       }
 *     }
 *
 * WHY A VERSION FIELD. The schedule is the one column in this project holding a
 * structure rather than a scalar, so it is the one column that can gain a shape
 * without a schema migration. Recording the version now costs two bytes and
 * means a future format can be recognised and upgraded on read instead of
 * guessed at. Omitting it is the mistake that makes JSON columns a liability.
 *
 * WHY DAY NAMES RATHER THAN NUMBERS. A stored schedule stays readable to a
 * support engineer looking at the row, and the mapping survives any future
 * change to the enum's numbering.
 *
 * DECODING IS DEFENSIVE. This column can be edited by hand, restored from a
 * partial backup, or mangled by a migration tool. Malformed content yields a
 * closed schedule and a logged warning rather than a fatal — a branch that
 * appears closed is a visible, correctable problem; a fatal on the bookings
 * screen is an outage.
 */
final class WeeklyScheduleSerializer
{
    public const FORMAT_VERSION = 1;

    /**
     * Encodes a schedule for storage.
     *
     * @throws JsonException Never in practice: the structure is built here from
     *                       scalars only, so it is always encodable.
     */
    public function serialize(WeeklySchedule $schedule): string
    {
        $days = [];

        foreach (DayOfWeek::all() as $day) {
            $periods = $schedule->forDay($day);

            if ($periods === []) {
                continue;
            }

            $encoded = [];

            foreach ($periods as $period) {
                $encoded[] = [
                    'open'  => $period->opensAt->toString(),
                    'close' => $period->closesAt->toString(),
                ];
            }

            $days[$day->key()] = $encoded;
        }

        return json_encode(
            ['v' => self::FORMAT_VERSION, 'days' => $days],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    /**
     * Rebuilds a schedule from stored JSON.
     *
     * Returns a closed schedule for null, empty or unreadable content. The
     * caller is expected to log; this class stays free of a logger dependency
     * so it remains a pure, trivially testable translation.
     *
     * @throws InvalidValueException Only when the content is structurally valid
     *                               but describes an impossible schedule, such
     *                               as overlapping periods — that is a genuine
     *                               data-integrity fault worth surfacing.
     */
    public function deserialize(?string $json): WeeklySchedule
    {
        if (null === $json || '' === trim($json)) {
            return WeeklySchedule::closed();
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return WeeklySchedule::closed();
        }

        if (!is_array($decoded)) {
            return WeeklySchedule::closed();
        }

        // Unknown future version: refuse to guess at a shape we do not know.
        $version = isset($decoded['v']) && is_numeric($decoded['v']) ? (int) $decoded['v'] : 0;

        if ($version > self::FORMAT_VERSION) {
            return WeeklySchedule::closed();
        }

        $days = $decoded['days'] ?? null;

        if (!is_array($days)) {
            return WeeklySchedule::closed();
        }

        $periods = [];

        foreach (DayOfWeek::all() as $day) {
            $entries = $days[$day->key()] ?? null;

            if (!is_array($entries) || $entries === []) {
                continue;
            }

            $dayPeriods = [];

            foreach ($entries as $entry) {
                $period = $this->decodePeriod($entry);

                if (null !== $period) {
                    $dayPeriods[] = $period;
                }
            }

            if ($dayPeriods !== []) {
                $periods[$day->value] = $dayPeriods;
            }
        }

        return WeeklySchedule::fromPeriods($periods);
    }

    /**
     * Decodes one period, or null when the entry is unusable.
     */
    private function decodePeriod(mixed $entry): ?OperatingHours
    {
        if (!is_array($entry)) {
            return null;
        }

        $open  = $entry['open'] ?? null;
        $close = $entry['close'] ?? null;

        if (!is_string($open) || !is_string($close)) {
            return null;
        }

        try {
            return OperatingHours::between(
                TimeOfDay::fromString($open),
                TimeOfDay::fromString($close)
            );
        } catch (InvalidValueException) {
            // A single malformed period is dropped rather than discarding the
            // whole day's hours, which would be a larger and less obvious loss.
            return null;
        }
    }
}
