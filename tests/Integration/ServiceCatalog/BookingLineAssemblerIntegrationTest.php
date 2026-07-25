<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\ServiceCatalog;

use AutoWashManager\Application\ServiceCatalog\BookingLineAssembler;
use AutoWashManager\Application\ServiceCatalog\Exception\BookingLineAssemblyException;
use AutoWashManager\Application\ServiceCatalog\RequestedService;
use AutoWashManager\Core\Event\DeferringEventDispatcher;
use AutoWashManager\Database\Transaction\TransactionManager;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Infrastructure\Persistence\Booking\BookingMapper;
use AutoWashManager\Infrastructure\Persistence\Booking\WpdbBookingRepository;
use AutoWashManager\Infrastructure\Persistence\ServiceCatalog\ServiceMapper;
use AutoWashManager\Infrastructure\Persistence\ServiceCatalog\WpdbServiceRepository;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The catalogue-to-booking seam, end to end over real SQL.
 *
 * The unit tests prove the assembler's logic against a fake. These prove the
 * guarantee that actually matters to an operator: that a booking, once written,
 * is immune to every later edit of the service it was built from. Both
 * aggregates are persisted and reloaded from the database, so nothing is being
 * asserted about shared in-memory objects.
 *
 * @covers \AutoWashManager\Application\ServiceCatalog\BookingLineAssembler
 */
final class BookingLineAssemblerIntegrationTest extends IntegrationTestCase
{
    private const BRANCH = 1;
    private const CUSTOMER = 10;
    private const VEHICLE = 20;

    private WpdbServiceRepository $services;
    private WpdbBookingRepository $bookings;
    private BookingLineAssembler $assembler;

    protected function setUp(): void
    {
        parent::setUp();

        $logger     = new NullLogger();
        $dispatcher = new DeferringEventDispatcher(new RecordingDispatcher());

        $this->services = new WpdbServiceRepository($this->wpdb, $logger, new ServiceMapper(), $dispatcher);

        $this->bookings = new WpdbBookingRepository(
            $this->wpdb,
            $logger,
            new BookingMapper(),
            $dispatcher,
            new TransactionManager($this->wpdb, $dispatcher, $logger),
        );

        $this->assembler = new BookingLineAssembler($this->services);
    }

    // ---------------------------------------------------------------------
    // Assembly against the real catalogue
    // ---------------------------------------------------------------------

    public function testABookingIsBuiltFromTheCatalogue(): void
    {
        $wash = $this->service('Exterior Wash', minorUnits: 5000, duration: 30);
        $wax  = $this->service('Wax', minorUnits: 2500, duration: 15);

        $id = $this->bookWith([
            new RequestedService($wash),
            new RequestedService($wax, 2),
        ]);

        $booking = $this->bookings->get($id);

        $this->assertCount(2, $booking->lines());
        $this->assertSame(10000, $booking->total()->minorUnits);
        $this->assertSame(60, $booking->durationInMinutes());
    }

    public function testTheSnapshotIsPersistedNotTheReference(): void
    {
        $wash = $this->service('Exterior Wash', minorUnits: 5000, duration: 30);

        $lines = $this->bookings->get($this->bookWith([new RequestedService($wash)]))->lines();

        $this->assertSame($wash->toInt(), $lines[0]->serviceId());
        $this->assertSame('Exterior Wash', $lines[0]->name());
        $this->assertSame(5000, $lines[0]->unitPrice()->minorUnits);
        $this->assertSame(30, $lines[0]->durationMinutes());
    }

    public function testTheRequestedOrderSurvivesPersistence(): void
    {
        $a = $this->service('Alpha');
        $b = $this->service('Bravo');
        $c = $this->service('Charlie');

        $id = $this->bookWith([
            new RequestedService($c),
            new RequestedService($a),
            new RequestedService($b),
        ]);

        $names = array_map(
            static fn ($line): string => $line->name(),
            $this->bookings->get($id)->lines()
        );

        $this->assertSame(['Charlie', 'Alpha', 'Bravo'], $names);
    }

    // ---------------------------------------------------------------------
    // The guarantee: a written booking is immune to catalogue edits
    // ---------------------------------------------------------------------

    public function testRepricingAServiceDoesNotChangeAnExistingBooking(): void
    {
        $wash = $this->service('Exterior Wash', minorUnits: 5000, duration: 30);
        $id   = $this->bookWith([new RequestedService($wash)]);

        $service = $this->services->get($wash);
        $service->changePrice(Money::fromMinorUnits(9999, Currency::fromCode('SAR')));
        $this->services->save($service);

        $booking = $this->bookings->get($id);

        $this->assertSame(5000, $booking->lines()[0]->unitPrice()->minorUnits);
        $this->assertSame(5000, $booking->total()->minorUnits, 'The stored total must not move either.');
    }

    public function testRenamingAServiceDoesNotChangeAnExistingBooking(): void
    {
        $wash = $this->service('Exterior Wash');
        $id   = $this->bookWith([new RequestedService($wash)]);

        $service = $this->services->get($wash);
        $service->rename('Basic Rinse');
        $this->services->save($service);

        $this->assertSame('Exterior Wash', $this->bookings->get($id)->lines()[0]->name());
    }

    public function testChangingAServiceDurationDoesNotMoveAnExistingBookingWindow(): void
    {
        $wash = $this->service('Exterior Wash', duration: 30);
        $id   = $this->bookWith([new RequestedService($wash)]);

        $service = $this->services->get($wash);
        $service->changeDuration(120);
        $this->services->save($service);

        $booking = $this->bookings->get($id);

        $this->assertSame(30, $booking->durationInMinutes());
        $this->assertSame(
            '2026-08-01T09:30:00+00:00',
            $booking->window()->end->format(DATE_ATOM),
            'A catalogue edit must never reschedule work already booked.'
        );
    }

    public function testRetiringAServiceDoesNotAffectExistingBookings(): void
    {
        $wash = $this->service('Exterior Wash', minorUnits: 5000);
        $id   = $this->bookWith([new RequestedService($wash)]);

        $service = $this->services->get($wash);
        $service->deactivate();
        $this->services->save($service);

        $booking = $this->bookings->get($id);

        $this->assertCount(1, $booking->lines());
        $this->assertSame('Exterior Wash', $booking->lines()[0]->name());
        $this->assertSame(5000, $booking->total()->minorUnits);
    }

    public function testARetiredServiceStillResolvesForReporting(): void
    {
        // The soft serviceId outlives retirement, so "revenue by service" still
        // joins even after the service leaves the catalogue.
        $wash = $this->service('Exterior Wash');
        $id   = $this->bookWith([new RequestedService($wash)]);

        $service = $this->services->get($wash);
        $service->deactivate();
        $this->services->save($service);

        $this->assertSame($wash->toInt(), $this->bookings->get($id)->lines()[0]->serviceId());
        $this->assertNotNull($this->services->find($wash), 'Retirement is not deletion.');
    }

    public function testSeveralEditsInSequenceLeaveTheBookingUntouched(): void
    {
        $wash = $this->service('Exterior Wash', minorUnits: 5000, duration: 30);
        $id   = $this->bookWith([new RequestedService($wash)]);

        $service = $this->services->get($wash);
        $service->rename('Renamed');
        $service->changePrice(Money::fromMinorUnits(1, Currency::fromCode('SAR')));
        $service->changeDuration(5);
        $service->deactivate();
        $this->services->save($service);

        $line = $this->bookings->get($id)->lines()[0];

        $this->assertSame('Exterior Wash', $line->name());
        $this->assertSame(5000, $line->unitPrice()->minorUnits);
        $this->assertSame(30, $line->durationMinutes());
    }

    // ---------------------------------------------------------------------
    // New bookings do see the new catalogue
    // ---------------------------------------------------------------------

    public function testANewBookingUsesTheCurrentPrice(): void
    {
        $wash  = $this->service('Exterior Wash', minorUnits: 5000, duration: 30);
        $first = $this->bookWith([new RequestedService($wash)]);

        $service = $this->services->get($wash);
        $service->changePrice(Money::fromMinorUnits(6500, Currency::fromCode('SAR')));
        $this->services->save($service);

        $second = $this->bookWith([new RequestedService($wash)], reference: 'BK-000002');

        $this->assertSame(5000, $this->bookings->get($first)->total()->minorUnits);
        $this->assertSame(6500, $this->bookings->get($second)->total()->minorUnits);
    }

    public function testARetiredServiceCannotStartANewBooking(): void
    {
        $wash    = $this->service('Exterior Wash');
        $service = $this->services->get($wash);
        $service->deactivate();
        $this->services->save($service);

        $this->expectException(BookingLineAssemblyException::class);
        $this->expectExceptionMessage('is retired');

        $this->assembler->assemble(BranchId::fromInt(self::BRANCH), [new RequestedService($wash)]);
    }

    public function testAnUnknownServiceCannotStartANewBooking(): void
    {
        $this->expectException(BookingLineAssemblyException::class);

        $this->assembler->assemble(
            BranchId::fromInt(self::BRANCH),
            [new RequestedService(ServiceId::fromInt(404))]
        );
    }

    public function testAServiceFromAnotherBranchIsNotBookableHere(): void
    {
        $theirs = $this->service('Exterior Wash', branchId: 2);

        $this->expectException(BookingLineAssemblyException::class);

        $this->assembler->assemble(BranchId::fromInt(self::BRANCH), [new RequestedService($theirs)]);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function service(
        string $name,
        int $branchId = self::BRANCH,
        int $minorUnits = 5000,
        int $duration = 30,
    ): ServiceId {
        $service = Service::create(
            branchId: BranchId::fromInt($branchId),
            name: $name,
            price: Money::fromMinorUnits($minorUnits, Currency::fromCode('SAR')),
            durationMinutes: $duration,
        );

        $this->services->save($service);

        return $service->requireId();
    }

    /**
     * Assembles the request and persists a booking built from it.
     *
     * @param list<RequestedService> $requested
     */
    private function bookWith(array $requested, string $reference = 'BK-000001'): BookingId
    {
        $lines = $this->assembler->assemble(BranchId::fromInt(self::BRANCH), $requested);

        $booking = Booking::schedule(
            branchId: BranchId::fromInt(self::BRANCH),
            customerId: CustomerId::fromInt(self::CUSTOMER),
            vehicleId: VehicleId::fromInt(self::VEHICLE),
            reference: BookingReference::fromString($reference),
            start: new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC')),
            lines: $lines,
        );

        $this->bookings->save($booking);

        return $booking->requireId();
    }
}
