<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Reporting;

use AutoWashManager\Domain\Shared\Money;

/**
 * One bucket of a completed-revenue time series: a day or a month, its completed
 * booking count, and their value.
 *
 * The bucket is a UTC calendar key — `Y-m-d` for a day, `Y-m` for a month — for
 * the portability reason set out on ReportPeriod. A consumer that needs the label
 * in a branch's local calendar must be aware the boundary is UTC.
 *
 * Completed only, in the branch's currency, for the same reason RevenueTotals is.
 */
final readonly class PeriodRevenue
{
    public function __construct(
        public string $bucket,
        public int $completedCount,
        public Money $revenue,
    ) {
    }
}
