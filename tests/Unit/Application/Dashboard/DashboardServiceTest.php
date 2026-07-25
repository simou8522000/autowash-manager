<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Dashboard;

use AutoWashManager\Application\Booking\BookingService;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Application\Dashboard\DashboardService;
use AutoWashManager\Application\ServiceCatalog\ServiceCatalogService;
use AutoWashManager\Application\Staff\StaffService;
use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Application\WashBay\WashBayService;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\Name\PersonName;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Shared\Timezone;
use AutoWashManager\Domain\Staff\Staff;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleType;
use AutoWashManager\Domain\WashBay\WashBay;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeBookingRepository;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeBranchRepository;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeReferenceGenerator;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use AutoWashManager\Tests\Unit\Application\Customer\Support\FakeCustomerRepository;
use AutoWashManager\Tests\Unit\Application\Dashboard\Support\RecordingBookingRepository;
use AutoWashManager\Tests\Unit\Application\ServiceCatalog\Support\FakeServiceRepository;
use AutoWashManager\Tests\Unit\Application\Staff\Support\FakeStaffRepository;
use AutoWashManager\Tests\Unit\Application\Vehicle\Support\FakeVehicleRepository;
use AutoWashManager\Tests\Unit\Application\WashBay\Support\FakeWashBayRepository;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * The dashboard service's own responsibilities: reading through the other
 * application services, deriving the operational panel from a SINGLE load of
 * today's bookings, applying the branch timezone to "today", and reporting the
 * static counts.
 *
 * It is exercised through REAL application services backed by in-memory fakes,
 * not doubles — the service depends on concrete services, so the honest way to
 * test it is to let those services run against fake repositories. The booking
 * repository is wrapped in a recorder purely to prove the single-load contract.
 *
 * The branch is Asia/Riyadh (UTC+3) throughout, because a UTC branch would hide
 * every timezone bug the "today" boundary can have.
 *
 * @covers \AutoWashManager\Application\Dashboard\DashboardService
 * @covers \AutoWashManager\Application\Dashboard\DashboardSummary
 */
final class DashboardServiceTest extends TestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;

    private const CUSTOMER = 10;
    private const VEHICLE = 20;

    /** 08:00 UTC = 11:00 in Riyadh, a mid-morning "now". */
    private const NOW = '2026-08-01 08:00:00';

    private DashboardService $service;
    private RecordingBookingRepository $bookingReads;
    private FakeBookingRepository $bookings;
    private FakeCustomerRepository $customers;
    private FakeVehicleRepository $vehicles;
    private FakeServiceRepository $services;
    private FakeStaffRepository $staff;
    private FakeWashBayRepository $washBays;
    private FakeBranchRepository $branches;
    private int $nextBookingId = 500;

    protected function setUp(): void
    {
        parent::setUp();

        $transaction = new FakeTransaction();

        $this->branches  = new FakeBranchRepository();
        $this->bookings  = new FakeBookingRepository($transaction);
        $this->customers = new FakeCustomerRepository($transaction);
        $this->vehicles  = new FakeVehicleRepository($transaction);
        $this->services  = new FakeServiceRepository($transaction);
        $this->staff     = new FakeStaffRepository($transaction);
        $this->washBays  = new FakeWashBayRepository($transaction);

        $this->branches->add($this->branch(self::BRANCH));

        $this->bookingReads = new RecordingBookingRepository($this->bookings);

        $bookingService = new BookingService(
            $this->bookingReads,
            $this->branches,
            $this->customers,
            $this->vehicles,
            new FakeReferenceGenerator(),
            $transaction,
        );

        $this->service = new DashboardService(
            $bookingService,
            new CustomerService($this->customers, $this->branches, $transaction),
            new VehicleService($this->vehicles, $this->customers, $transaction),
            new ServiceCatalogService($this->services, $this->branches, $transaction),
            new StaffService($this->staff, $this->branches, $transaction),
            new WashBayService($this->washBays, $this->branches, $transaction),
        );
    }

    // ---------------------------------------------------------------------
    // Status bucketing
    // ---------------------------------------------------------------------

    public function testTheStatusBucketsCountToday(): void
    {
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 14:00:00');
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 15:00:00');
        $this->seedBooking(BookingStatus::InProgress, '2026-08-01 10:00:00');
        $this->seedBooking(BookingStatus::Completed, '2026-08-01 09:00:00');
        $this->seedBooking(BookingStatus::Cancelled, '2026-08-01 09:30:00');
        $this->seedBooking(BookingStatus::NoShow, '2026-08-01 08:30:00');

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertSame(6, $summary->todayTotal);
        $this->assertSame(2, $summary->scheduledCount);
        $this->assertSame(1, $summary->inProgressCount);
        $this->assertSame(1, $summary->completedTodayCount);
        $this->assertSame(1, $summary->cancelledTodayCount);
        $this->assertSame(1, $summary->noShowTodayCount);
    }

    public function testAFreshBranchReportsZeroesRatherThanFailing(): void
    {
        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertSame(0, $summary->todayTotal);
        $this->assertFalse($summary->hasBookingsToday());
        $this->assertSame([], $summary->upcoming);
        $this->assertSame([], $summary->inProgress);
        $this->assertSame([], $summary->recentActivity);
        $this->assertSame(0, $summary->customerCount);
    }

    // ---------------------------------------------------------------------
    // Branch scoping
    // ---------------------------------------------------------------------

    public function testAnotherBranchsBookingsAreNotCounted(): void
    {
        $this->branches->add($this->branch(self::OTHER_BRANCH));

        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 14:00:00', self::BRANCH);
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 14:00:00', self::OTHER_BRANCH);

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertSame(1, $summary->todayTotal);
    }

    public function testTheStaticCountsAreScopedToTheBranch(): void
    {
        $this->branches->add($this->branch(self::OTHER_BRANCH));

        $this->seedCustomer(self::CUSTOMER, self::BRANCH);
        $this->seedCustomer(self::CUSTOMER + 1, self::BRANCH);
        $this->seedCustomer(99, self::OTHER_BRANCH);

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertSame(2, $summary->customerCount);
    }

    // ---------------------------------------------------------------------
    // Timezone conversion of "today"
    // ---------------------------------------------------------------------

    public function testABookingLaterTodayInBranchTimeCounts(): void
    {
        // 23:00 Riyadh on 1 Aug is 20:00 UTC on 1 Aug — still today for the branch.
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 20:00:00');

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertSame(1, $summary->todayTotal);
    }

    public function testABookingThatIsTomorrowInBranchTimeIsExcluded(): void
    {
        // 22:00 UTC on 1 Aug is 01:00 Riyadh on 2 Aug — tomorrow for the branch,
        // even though it is still "today" in UTC.
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 22:00:00');

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertSame(0, $summary->todayTotal);
    }

    public function testAnEarlyMorningBranchBookingStillYesterdayInUtcIsIncluded(): void
    {
        // 00:30 Riyadh on 1 Aug is 21:30 UTC on 31 Jul — yesterday in UTC, but
        // today for the branch, so it must be counted.
        $this->seedBooking(BookingStatus::Completed, '2026-07-31 21:30:00');

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertSame(1, $summary->todayTotal);
        $this->assertSame(1, $summary->completedTodayCount);
    }

    public function testYesterdayAndTomorrowAreBothExcluded(): void
    {
        $this->seedBooking(BookingStatus::Completed, '2026-07-30 09:00:00');
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-03 09:00:00');

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertSame(0, $summary->todayTotal);
    }

    // ---------------------------------------------------------------------
    // Upcoming
    // ---------------------------------------------------------------------

    public function testUpcomingHoldsFutureScheduledBookingsSoonestFirst(): void
    {
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 16:00:00');
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 14:00:00');
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 15:00:00');

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $starts = array_map(
            static fn (Booking $b): string => $b->window()->start->format('H:i'),
            $summary->upcoming
        );

        $this->assertSame(['14:00', '15:00', '16:00'], $starts);
    }

    public function testUpcomingExcludesScheduledSlotsAlreadyPassed(): void
    {
        // now is 11:00 Riyadh. A 09:00 scheduled slot is overdue, not upcoming.
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 06:00:00'); // 09:00 Riyadh
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 14:00:00'); // 17:00 Riyadh

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertCount(1, $summary->upcoming);
        $this->assertSame('14:00', $summary->upcoming[0]->window()->start->format('H:i'));
    }

    public function testUpcomingIgnoresBookingsThatAreNotScheduled(): void
    {
        // An in-progress or completed booking is never "upcoming", whatever its time.
        $this->seedBooking(BookingStatus::InProgress, '2026-08-01 18:00:00');
        $this->seedBooking(BookingStatus::Completed, '2026-08-01 19:00:00');

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertSame([], $summary->upcoming);
    }

    public function testUpcomingIsCappedAtFive(): void
    {
        for ($hour = 12; $hour <= 20; ++$hour) {
            $this->seedBooking(BookingStatus::Scheduled, sprintf('2026-08-01 %02d:00:00', $hour));
        }

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertCount(5, $summary->upcoming);
    }

    // ---------------------------------------------------------------------
    // In progress and recent activity
    // ---------------------------------------------------------------------

    public function testInProgressHoldsEveryInProgressBooking(): void
    {
        $this->seedBooking(BookingStatus::InProgress, '2026-08-01 09:00:00');
        $this->seedBooking(BookingStatus::InProgress, '2026-08-01 10:00:00');
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 14:00:00');

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertCount(2, $summary->inProgress);
        foreach ($summary->inProgress as $booking) {
            $this->assertSame(BookingStatus::InProgress, $booking->status());
        }
    }

    public function testRecentActivityIsNewestFirst(): void
    {
        $this->seedBooking(BookingStatus::Completed, '2026-08-01 09:00:00');
        $this->seedBooking(BookingStatus::InProgress, '2026-08-01 11:00:00');
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 15:00:00');

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $starts = array_map(
            static fn (Booking $b): string => $b->window()->start->format('H:i'),
            $summary->recentActivity
        );

        $this->assertSame(['15:00', '11:00', '09:00'], $starts);
    }

    public function testRecentActivityIsCappedAtEight(): void
    {
        for ($hour = 8; $hour <= 20; ++$hour) {
            $this->seedBooking(BookingStatus::Scheduled, sprintf('2026-08-01 %02d:00:00', $hour));
        }

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertCount(8, $summary->recentActivity);
    }

    // ---------------------------------------------------------------------
    // Static counts
    // ---------------------------------------------------------------------

    public function testEveryStaticCountReflectsWhatWasSeeded(): void
    {
        $this->seedCustomer(self::CUSTOMER, self::BRANCH);
        $this->seedCustomer(self::CUSTOMER + 1, self::BRANCH);
        $this->seedVehicle(self::VEHICLE, self::BRANCH, self::CUSTOMER);
        $this->seedService(self::BRANCH);
        $this->seedService(self::BRANCH);
        $this->seedService(self::BRANCH);
        $this->seedStaff(self::BRANCH);
        $this->seedWashBay(self::BRANCH);
        $this->seedWashBay(self::BRANCH);

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertSame(2, $summary->customerCount);
        $this->assertSame(1, $summary->vehicleCount);
        $this->assertSame(3, $summary->serviceCount);
        $this->assertSame(1, $summary->staffCount);
        $this->assertSame(2, $summary->washBayCount);
    }

    // ---------------------------------------------------------------------
    // The single-load contract
    // ---------------------------------------------------------------------

    public function testTodaysBookingsAreLoadedExactlyOnce(): void
    {
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 14:00:00');
        $this->seedBooking(BookingStatus::InProgress, '2026-08-01 10:00:00');
        $this->seedBooking(BookingStatus::Completed, '2026-08-01 09:00:00');

        $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertSame(1, $this->bookingReads->scheduledBetweenCalls);
    }

    public function testNoPerWidgetOrPerStatusBookingQueryIsIssued(): void
    {
        // Everything operational is derived from the single scheduledBetween load;
        // no findAll, no per-customer or per-vehicle booking read is used.
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 14:00:00');

        $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertSame(0, $this->bookingReads->findAllCalls);
        $this->assertSame(0, $this->bookingReads->findForCustomerCalls);
        $this->assertSame(0, $this->bookingReads->findForVehicleCalls);
    }

    public function testTheSingleLoadRequestsTheFullDayPage(): void
    {
        // Proven indirectly: five distinct statuses all today are all counted,
        // which is only possible if one unfiltered load returned them together.
        $this->seedBooking(BookingStatus::Scheduled, '2026-08-01 14:00:00');
        $this->seedBooking(BookingStatus::InProgress, '2026-08-01 10:00:00');
        $this->seedBooking(BookingStatus::Completed, '2026-08-01 09:00:00');
        $this->seedBooking(BookingStatus::Cancelled, '2026-08-01 09:30:00');
        $this->seedBooking(BookingStatus::NoShow, '2026-08-01 08:30:00');

        $summary = $this->service->summarise($this->branch(self::BRANCH), $this->now());

        $this->assertSame(1, $this->bookingReads->scheduledBetweenCalls);
        $this->assertSame(5, $summary->todayTotal);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW, new DateTimeZone('UTC'));
    }

    private function seedBooking(BookingStatus $status, string $startUtc, int $branchId = self::BRANCH): void
    {
        $booking = Booking::reconstitute(
            id: BookingId::fromInt($this->nextBookingId),
            branchId: BranchId::fromInt($branchId),
            customerId: CustomerId::fromInt(self::CUSTOMER),
            vehicleId: VehicleId::fromInt(self::VEHICLE),
            reference: BookingReference::fromString(sprintf('BK-%06d', $this->nextBookingId)),
            status: $status,
            start: new DateTimeImmutable($startUtc, new DateTimeZone('UTC')),
            notes: null,
            lines: [$this->line()],
            createdAt: $this->now(),
            updatedAt: $this->now(),
        );

        ++$this->nextBookingId;

        $this->bookings->seed($booking);
    }

    private function line(): BookingLine
    {
        return BookingLine::create(
            serviceId: 1,
            name: 'Exterior Wash',
            unitPrice: Money::fromMinorUnits(5000, Currency::fromCode('SAR')),
            durationMinutes: 30,
            quantity: 1,
        );
    }

    private function seedCustomer(int $id, int $branchId): void
    {
        $customer = Customer::create(
            branchId: BranchId::fromInt($branchId),
            name: PersonName::of('Owner', (string) $id),
            phone: PhoneNumber::fromInput('+96650000' . str_pad((string) $id, 4, '0', STR_PAD_LEFT)),
        );

        $this->customers->save($customer);
    }

    private function seedVehicle(int $id, int $branchId, int $customerId): void
    {
        $vehicle = Vehicle::register(
            branchId: BranchId::fromInt($branchId),
            customerId: CustomerId::fromInt($customerId),
            plate: PlateNumber::fromString('ABC' . $id),
            type: VehicleType::Car,
        );

        $this->vehicles->save($vehicle);
    }

    private function seedService(int $branchId): void
    {
        $service = Service::create(
            branchId: BranchId::fromInt($branchId),
            name: 'Wash ' . $this->services->saveCount,
            price: Money::fromMinorUnits(5000, Currency::fromCode('SAR')),
            durationMinutes: 30,
        );

        $this->services->save($service);
    }

    private function seedStaff(int $branchId): void
    {
        $staff = Staff::create(
            branchId: BranchId::fromInt($branchId),
            fullName: 'Sara Ahmed',
        );

        $this->staff->save($staff);
    }

    private function seedWashBay(int $branchId): void
    {
        $bay = WashBay::create(
            branchId: BranchId::fromInt($branchId),
            name: 'Bay ' . $this->washBays->saveCount,
        );

        $this->washBays->save($bay);
    }

    private function branch(int $id): Branch
    {
        $branch = Branch::create(
            slug: Slug::fromString('branch-' . $id),
            name: 'Branch ' . $id,
            timezone: Timezone::fromString('Asia/Riyadh'),
            currency: Currency::fromCode('SAR'),
        );
        $branch->assignId(BranchId::fromInt($id));

        return $branch;
    }
}
