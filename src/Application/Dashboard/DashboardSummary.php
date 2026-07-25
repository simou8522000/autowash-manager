<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Dashboard;

use AutoWashManager\Domain\Booking\Booking;

/**
 * A read-only snapshot of one branch's operational day, assembled by
 * DashboardService for the dashboard screen.
 *
 * DELIBERATELY A PLAIN DTO. It carries numbers the cards show and lists the
 * operational panels render, and nothing else — no behaviour, no rules, no
 * loading. Everything in it was derived from a single load of today's bookings
 * plus five count reads, so a consumer can render the whole dashboard without
 * touching a service again.
 *
 * THE LISTS CARRY Booking AGGREGATES, not view rows. Presentation already knows
 * how to read a Booking (BookingListView does), and resolving customer and
 * vehicle names is a Presentation concern the screen handles with its own capped
 * reads — keeping it out of here is what lets this DTO be produced and asserted
 * with WordPress unloaded.
 *
 * NO MONEY. The dashboard is an operational overview, not a report: revenue and
 * every aggregation belong to the Reports module, which is where a summing query
 * is justified. There is deliberately no total, no takings, no average here.
 */
final readonly class DashboardSummary
{
    /**
     * @param list<Booking> $upcoming       Next scheduled bookings still to come today, soonest first.
     * @param list<Booking> $inProgress      Bookings currently in progress.
     * @param list<Booking> $recentActivity  Today's bookings, most recent first.
     */
    public function __construct(
        public int $todayTotal,
        public int $scheduledCount,
        public int $inProgressCount,
        public int $completedTodayCount,
        public int $cancelledTodayCount,
        public int $noShowTodayCount,
        public array $upcoming,
        public array $inProgress,
        public array $recentActivity,
        public int $customerCount,
        public int $vehicleCount,
        public int $serviceCount,
        public int $staffCount,
        public int $washBayCount,
    ) {
    }

    /**
     * Whether the branch has taken any booking at all today.
     *
     * The dashboard uses this to choose between the operational panels and a
     * quiet "nothing yet today" state, without a consumer having to know which
     * of the counts to test.
     */
    public function hasBookingsToday(): bool
    {
        return $this->todayTotal > 0;
    }
}
