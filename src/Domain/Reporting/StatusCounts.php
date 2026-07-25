<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Reporting;

use AutoWashManager\Domain\Booking\BookingStatus;

/**
 * How many bookings a branch had in each status over one range.
 *
 * A read model produced by one `GROUP BY status` query. It answers the
 * completed-vs-cancelled, no-show-rate and bookings-by-status questions from a
 * single pass, rather than one count query per status.
 *
 * NO MONEY HERE. Counts are just counts — a cancelled booking is one cancelled
 * booking whatever its value would have been. Revenue lives in RevenueTotals,
 * and the two are deliberately separate so a count is never mistaken for a sum.
 */
final readonly class StatusCounts
{
    public function __construct(
        public int $scheduled,
        public int $inProgress,
        public int $completed,
        public int $cancelled,
        public int $noShow,
    ) {
    }

    /**
     * Builds the counts from a status-value => count map, defaulting any absent
     * status to zero. Unknown keys are ignored: a status the enum does not define
     * is not this read model's to invent.
     *
     * @param array<string, int> $counts
     */
    public static function fromMap(array $counts): self
    {
        return new self(
            scheduled: $counts[BookingStatus::Scheduled->value] ?? 0,
            inProgress: $counts[BookingStatus::InProgress->value] ?? 0,
            completed: $counts[BookingStatus::Completed->value] ?? 0,
            cancelled: $counts[BookingStatus::Cancelled->value] ?? 0,
            noShow: $counts[BookingStatus::NoShow->value] ?? 0,
        );
    }

    public function total(): int
    {
        return $this->scheduled + $this->inProgress + $this->completed + $this->cancelled + $this->noShow;
    }
}
