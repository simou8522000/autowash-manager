<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Dashboard;

use AutoWashManager\Application\Booking\BookingService;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Application\ServiceCatalog\ServiceCatalogService;
use AutoWashManager\Application\Staff\StaffService;
use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Application\WashBay\WashBayService;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Pagination;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Assembles one branch's operational day for the dashboard.
 *
 * READ-ONLY ORCHESTRATION, AND NOTHING ELSE. It calls existing Application read
 * APIs, buckets what comes back, and returns a DashboardSummary. It holds no
 * business rule — which statuses are terminal, how a booking is priced, what
 * "active" means — because those belong to the modules it reads from. If a rule
 * seems to be forming here, it is in the wrong place.
 *
 * IT DEPENDS ON APPLICATION SERVICES, NEVER ON REPOSITORIES. A dashboard that
 * reached for repositories would duplicate the branch-scoping every service
 * already enforces and would re-import the layering the services exist to hide.
 * The branch is passed in — the screen has already resolved it for the switcher —
 * so BranchService is not among the dependencies either.
 *
 * ONE LOAD OF TODAY'S BOOKINGS, DERIVING EVERYTHING. The operational panel — the
 * headline count, the five status counts, the in-progress list, the upcoming
 * list and the activity feed — is derived from a SINGLE scheduledBetween() call.
 * Issuing one query per widget, or one per status, would turn a page of numbers
 * into fifteen round trips, each hydrating rows and lines it does not need. The
 * single load is capped at Pagination::MAX_PER_PAGE (200); a branch above that in
 * one day would see its status buckets drawn from the loaded page while the
 * headline count stays exact, which is the documented ceiling of this approach
 * and far beyond a single wash's daily volume.
 *
 * THE FIVE STATIC COUNTS ARE COUNTS, NOT LOADS. Customers, vehicles, services,
 * staff and bays are read with a size-1 page purely for PaginatedResult::$total —
 * the repository computes it with a COUNT, so a single tiny query yields each
 * number without hydrating a roster.
 *
 * TIMEZONE: ONE BOUNDARY, THE SAME AS BOOKING. "Today" is a whole day in the
 * BRANCH'S timezone, converted to UTC once before the query, because the
 * Application layer and storage are UTC throughout. Without that, a branch east
 * or west of UTC would show yesterday's or tomorrow's tail.
 */
final class DashboardService
{
    private const UPCOMING_LIMIT = 5;
    private const ACTIVITY_LIMIT = 8;

    /**
     * The single today-load's page size. At the ceiling deliberately: it is the
     * largest a branch's day can be while every status bucket stays exact.
     */
    private const TODAY_PAGE_SIZE = 200;

    public function __construct(
        private readonly BookingService $bookings,
        private readonly CustomerService $customers,
        private readonly VehicleService $vehicles,
        private readonly ServiceCatalogService $services,
        private readonly StaffService $staff,
        private readonly WashBayService $washBays,
    ) {
    }

    /**
     * Builds the branch's operational snapshot as of $now.
     *
     * $now is injectable so the day boundary and the "still to come" cut are
     * testable without touching the system clock — the same discipline
     * BookingService applies to its past-date rule.
     */
    public function summarise(Branch $branch, ?DateTimeImmutable $now = null): DashboardSummary
    {
        $branchId = $branch->requireId();
        $now      = $this->now($now);
        $today    = $this->today($branch, $now);

        // The single load. Empty status list = any status; the page is ordered by
        // scheduled start, ascending, which every derivation below relies on.
        $todaysBookings = $this->bookings->scheduledBetween(
            $branchId,
            [],
            $today,
            Pagination::of(self::TODAY_PAGE_SIZE)
        );

        $items      = $todaysBookings->items;
        $inProgress = $this->withStatus($items, BookingStatus::InProgress);

        return new DashboardSummary(
            todayTotal: $todaysBookings->total,
            scheduledCount: count($this->withStatus($items, BookingStatus::Scheduled)),
            inProgressCount: count($inProgress),
            completedTodayCount: count($this->withStatus($items, BookingStatus::Completed)),
            cancelledTodayCount: count($this->withStatus($items, BookingStatus::Cancelled)),
            noShowTodayCount: count($this->withStatus($items, BookingStatus::NoShow)),
            upcoming: $this->upcoming($items, $now),
            inProgress: $inProgress,
            recentActivity: $this->recentActivity($items),
            customerCount: $this->customers->list($branchId, Pagination::of(1))->total,
            vehicleCount: $this->vehicles->list($branchId, Pagination::of(1))->total,
            serviceCount: $this->services->list($branchId, Pagination::of(1))->total,
            staffCount: $this->staff->list($branchId, Pagination::of(1))->total,
            washBayCount: $this->washBays->list($branchId, Pagination::of(1))->total,
        );
    }

    // -----------------------------------------------------------------------
    // Derivations from the single load
    // -----------------------------------------------------------------------

    /**
     * The bookings of one status, order preserved.
     *
     * @param list<Booking> $items
     *
     * @return list<Booking>
     */
    private function withStatus(array $items, BookingStatus $status): array
    {
        return array_values(array_filter(
            $items,
            static fn (Booking $b): bool => $b->status() === $status
        ));
    }

    /**
     * The next scheduled bookings still to come, soonest first.
     *
     * "Still to come" is measured against $now: a scheduled slot earlier in the
     * day that has not been started is not upcoming, it is overdue, and belongs on
     * the operator's mind through the plain scheduled count rather than the
     * "what's next" list. The items are already start-ascending, so this only
     * filters and truncates.
     *
     * @param list<Booking> $items
     *
     * @return list<Booking>
     */
    private function upcoming(array $items, DateTimeImmutable $now): array
    {
        $upcoming = array_values(array_filter(
            $items,
            static fn (Booking $b): bool => BookingStatus::Scheduled === $b->status()
                && $b->window()->start >= $now
        ));

        return array_slice($upcoming, 0, self::UPCOMING_LIMIT);
    }

    /**
     * Today's bookings, most recent slot first.
     *
     * The operational "what has been happening" feed. Derived from the same load,
     * reversed because the load is ascending and a feed reads newest-first.
     *
     * @param list<Booking> $items
     *
     * @return list<Booking>
     */
    private function recentActivity(array $items): array
    {
        return array_slice(array_reverse($items), 0, self::ACTIVITY_LIMIT);
    }

    // -----------------------------------------------------------------------
    // Time
    // -----------------------------------------------------------------------

    /**
     * The branch-local day containing $now, as a UTC range.
     *
     * Midnight-to-midnight in the branch's own timezone: an operator asking "what
     * is today" means their day, not UTC's. The range is half-open in effect —
     * findScheduledBetween compares `>= start` and `< end` — so a booking at the
     * stroke of tomorrow's midnight belongs to tomorrow.
     */
    private function today(Branch $branch, DateTimeImmutable $now): DateRange
    {
        $zone     = $branch->timezone()->toDateTimeZone();
        $localNow = $now->setTimezone($zone);

        $dayStart = new DateTimeImmutable($localNow->format('Y-m-d') . ' 00:00:00', $zone);
        $dayEnd   = $dayStart->modify('+1 day');

        // between() converts both bounds to UTC itself.
        return DateRange::between($dayStart, $dayEnd);
    }

    /**
     * The service's single point of contact with the clock, normalised to UTC —
     * the same shape BookingService uses. Application may read the clock; the
     * branch's timezone is applied on top of a UTC instant, never the reverse.
     */
    private function now(?DateTimeImmutable $now): DateTimeImmutable
    {
        return ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
    }
}
