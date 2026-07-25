<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Reports;

use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Timezone;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Resolves a report's date range from a preset or a custom pair, entered in the
 * branch's local time and converted once to a UTC DateRange.
 *
 * THIS IS THE TIMEZONE BOUNDARY FOR THE REPORTS SCREEN, and the only place it is
 * crossed — the same discipline BookingScreen, DashboardService and ReportService
 * each apply. An operator picks "this month" or types two local dates; everything
 * below Presentation is UTC, so the conversion happens here and nowhere else.
 *
 * DELIBERATELY FREE OF WORDPRESS, like the FormInput classes: the screen does the
 * $_GET sanitising and hands this class clean strings, and this class does the
 * date arithmetic. That split is what makes the range logic — the correctness-
 * sensitive part — unit-testable with WordPress unloaded.
 *
 * IT DOES NO AGGREGATION. It produces the range; the totals over that range are
 * the reporting layer's, computed in SQL. This class never counts or sums.
 *
 * The `from`/`to` labels it carries are the LOCAL inclusive day bounds, kept so
 * the view can redisplay the custom inputs and mark the active preset without
 * recomputing anything.
 */
final class ReportRange
{
    public const TODAY  = 'today';
    public const WEEK   = 'week';
    public const MONTH  = 'month';
    public const CUSTOM = 'custom';

    private function __construct(
        public readonly string $preset,
        public readonly DateRange $range,
        public readonly string $fromLabel,
        public readonly string $toLabel,
    ) {
    }

    /**
     * Builds the range for a preset, or for a custom pair, in the branch's
     * timezone as of $now.
     *
     * An unknown preset, or a custom request with an unparseable or absent date,
     * falls back to the current month — a sane default a report can always show
     * rather than an error. A custom pair given the wrong way round is put back in
     * order rather than refused.
     */
    public static function fromRequest(
        Timezone $branchTimezone,
        string $preset,
        ?string $from,
        ?string $to,
        DateTimeImmutable $now,
    ): self {
        $zone     = $branchTimezone->toDateTimeZone();
        $localNow = $now->setTimezone($zone);

        return match ($preset) {
            self::TODAY  => self::forDays($localNow, $localNow, self::TODAY, $zone),
            self::WEEK   => self::week($localNow, $zone),
            self::CUSTOM => self::custom($from, $to, $localNow, $zone),
            default      => self::month($localNow, $zone),
        };
    }

    // -----------------------------------------------------------------------
    // Presets
    // -----------------------------------------------------------------------

    private static function week(DateTimeImmutable $localNow, DateTimeZone $zone): self
    {
        // The local week Monday–Sunday containing today. 'monday this week' is
        // PHP's own idiom and lands on the current week's Monday.
        $monday = $localNow->modify('monday this week');

        return self::forDays($monday, $monday->modify('+6 days'), self::WEEK, $zone);
    }

    private static function month(DateTimeImmutable $localNow, DateTimeZone $zone): self
    {
        $first = new DateTimeImmutable($localNow->format('Y-m') . '-01 00:00:00', $zone);

        return self::forDays($first, $first->modify('+1 month')->modify('-1 day'), self::MONTH, $zone);
    }

    private static function custom(
        ?string $from,
        ?string $to,
        DateTimeImmutable $localNow,
        DateTimeZone $zone,
    ): self {
        $start = self::parseLocalDay($from, $zone);
        $end   = self::parseLocalDay($to, $zone);

        if (null === $start || null === $end) {
            // Not a usable custom request — show the month rather than an error.
            return self::month($localNow, $zone);
        }

        // Forgive a reversed pair rather than refusing it.
        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        return self::forDays($start, $end, self::CUSTOM, $zone);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Builds the range from an inclusive first and last LOCAL day.
     *
     * The stored end is the midnight AFTER the last day, so the reporting layer's
     * half-open `>= start AND < end` includes the whole of the last day. Both
     * bounds are local instants; DateRange::between converts them to UTC.
     */
    private static function forDays(
        DateTimeImmutable $firstDay,
        DateTimeImmutable $lastDay,
        string $preset,
        DateTimeZone $zone,
    ): self {
        $start = new DateTimeImmutable($firstDay->format('Y-m-d') . ' 00:00:00', $zone);
        $end   = new DateTimeImmutable($lastDay->format('Y-m-d') . ' 00:00:00', $zone);
        $end   = $end->modify('+1 day');

        return new self(
            $preset,
            DateRange::between($start, $end),
            $firstDay->format('Y-m-d'),
            $lastDay->format('Y-m-d'),
        );
    }

    /**
     * Parses a `Y-m-d` local day, or null when absent or malformed.
     *
     * The round trip is compared so a near miss like 2026-02-30 — which PHP would
     * roll into March — is rejected rather than silently shifted.
     */
    private static function parseLocalDay(?string $value, DateTimeZone $zone): ?DateTimeImmutable
    {
        if (null === $value || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value . ' 00:00:00', $zone);

        if (false === $parsed || $parsed->format('Y-m-d') !== $value) {
            return null;
        }

        return $parsed;
    }
}
