<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Reporting;

/**
 * The bucket size of a revenue time series.
 *
 * The value is the number of leading characters of a stored `Y-m-d H:i:s`
 * datetime that identify the bucket: ten for a calendar day (`Y-m-d`), seven for
 * a month (`Y-m`). That a bucket key is a substring of the stored string — rather
 * than a call to a date function — is deliberate: SUBSTR is one of the few
 * expressions MySQL and SQLite share identically, so the same query runs against
 * the real engine in production and against SQLite in the integration suite
 * (AbstractRepository's portability rule).
 *
 * THE BUCKETS ARE UTC. The stored datetime is UTC, so a substring of it is a UTC
 * day or month. Shifting to a branch's local calendar day would need a
 * timezone-aware datetime function, and there is no such function common to both
 * engines — so bucketing stays UTC, while the RANGE a series is computed over is
 * branch-local-exact (its boundaries are converted to UTC before the query). A
 * branch far from UTC therefore sees exact totals with buckets cut on the UTC
 * day; the alternative, grouping in PHP, would mean loading every row the module
 * exists to avoid loading.
 */
enum ReportPeriod: string
{
    case Day   = 'day';
    case Month = 'month';

    /**
     * How many leading characters of a `Y-m-d H:i:s` string identify the bucket.
     */
    public function bucketLength(): int
    {
        return match ($this) {
            self::Day   => 10,
            self::Month => 7,
        };
    }
}
