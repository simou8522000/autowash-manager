<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\ServiceCatalog;

use AutoWashManager\Application\ServiceCatalog\BookingLineAssembler;
use AutoWashManager\Application\ServiceCatalog\Exception\BookingLineAssemblyException;
use AutoWashManager\Application\ServiceCatalog\RequestedService;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Tests\Unit\Application\ServiceCatalog\Support\FakeServiceRepository;
use PHPUnit\Framework\TestCase;

/**
 * The assembler's own responsibilities: resolving the catalogue, refusing what
 * cannot be booked, and freezing the snapshot.
 *
 * @covers \AutoWashManager\Application\ServiceCatalog\BookingLineAssembler
 * @covers \AutoWashManager\Application\ServiceCatalog\Exception\BookingLineAssemblyException
 */
final class BookingLineAssemblerTest extends TestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;

    private BookingLineAssembler $assembler;
    private FakeServiceRepository $services;

    protected function setUp(): void
    {
        parent::setUp();

        $this->services  = new FakeServiceRepository();
        $this->assembler = new BookingLineAssembler($this->services);
    }

    // ---------------------------------------------------------------------
    // Snapshot construction
    // ---------------------------------------------------------------------

    public function testALineIsBuiltFromTheService(): void
    {
        $id = $this->service('Exterior Wash', minorUnits: 5000, duration: 30);

        $lines = $this->assembler->assemble($this->branch(), [new RequestedService($id)]);

        $this->assertCount(1, $lines);
        $this->assertSame('Exterior Wash', $lines[0]->name());
        $this->assertSame(5000, $lines[0]->unitPrice()->minorUnits);
        $this->assertSame(30, $lines[0]->durationMinutes());
        $this->assertSame(1, $lines[0]->quantity());
    }

    public function testTheLineCarriesTheServiceIdAsASoftReference(): void
    {
        // The id survives alongside the snapshot so reporting can group by
        // service even after a rename.
        $id = $this->service('Exterior Wash');

        $lines = $this->assembler->assemble($this->branch(), [new RequestedService($id)]);

        $this->assertSame($id->toInt(), $lines[0]->serviceId());
    }

    public function testTheRequestedQuantityIsApplied(): void
    {
        $id = $this->service('Exterior Wash', minorUnits: 2500, duration: 15);

        $lines = $this->assembler->assemble($this->branch(), [new RequestedService($id, 3)]);

        $this->assertSame(3, $lines[0]->quantity());
        $this->assertSame(7500, $lines[0]->total()->minorUnits);
        $this->assertSame(45, $lines[0]->totalDurationMinutes());
    }

    public function testTheCurrencyComesFromTheServicePrice(): void
    {
        $id = $this->service('Exterior Wash', currency: 'JPY', minorUnits: 1000);

        $lines = $this->assembler->assemble($this->branch(), [new RequestedService($id)]);

        $this->assertSame('JPY', $lines[0]->currency()->code);
        $this->assertSame('1000', $lines[0]->unitPrice()->toDecimalString());
    }

    public function testSeveralServicesBecomeSeveralLines(): void
    {
        $a = $this->service('Exterior Wash');
        $b = $this->service('Interior Clean');

        $lines = $this->assembler->assemble($this->branch(), [
            new RequestedService($a),
            new RequestedService($b),
        ]);

        $this->assertCount(2, $lines);
    }

    public function testTheRequestedOrderIsPreserved(): void
    {
        // The repository promises no ordering, and the fake returns store order.
        // Line order becomes the persisted position, so the request must win.
        $a = $this->service('Alpha');
        $b = $this->service('Bravo');
        $c = $this->service('Charlie');

        $lines = $this->assembler->assemble($this->branch(), [
            new RequestedService($c),
            new RequestedService($a),
            new RequestedService($b),
        ]);

        $this->assertSame(['Charlie', 'Alpha', 'Bravo'], array_map(
            static fn ($line): string => $line->name(),
            $lines
        ));
    }

    // ---------------------------------------------------------------------
    // Snapshots are frozen at assembly time
    // ---------------------------------------------------------------------

    public function testALaterRepriceDoesNotTouchAnAssembledLine(): void
    {
        $id      = $this->service('Exterior Wash', minorUnits: 5000);
        $lines   = $this->assembler->assemble($this->branch(), [new RequestedService($id)]);
        $service = $this->services->get($id);

        $service->changePrice(Money::fromMinorUnits(9999, Currency::fromCode('SAR')));

        $this->assertSame(5000, $lines[0]->unitPrice()->minorUnits, 'The snapshot must be frozen.');
    }

    public function testALaterRenameDoesNotTouchAnAssembledLine(): void
    {
        $id      = $this->service('Exterior Wash');
        $lines   = $this->assembler->assemble($this->branch(), [new RequestedService($id)]);
        $service = $this->services->get($id);

        $service->rename('Something Else');

        $this->assertSame('Exterior Wash', $lines[0]->name());
    }

    public function testANewAssemblySeesTheNewValues(): void
    {
        $id      = $this->service('Exterior Wash', minorUnits: 5000);
        $service = $this->services->get($id);
        $service->changePrice(Money::fromMinorUnits(6500, Currency::fromCode('SAR')));

        $lines = $this->assembler->assemble($this->branch(), [new RequestedService($id)]);

        $this->assertSame(6500, $lines[0]->unitPrice()->minorUnits);
    }

    // ---------------------------------------------------------------------
    // What cannot be booked
    // ---------------------------------------------------------------------

    public function testAnUnknownServiceIsRejected(): void
    {
        $this->expectException(BookingLineAssemblyException::class);
        $this->expectExceptionMessage('are not in branch 1\'s catalogue');

        $this->assembler->assemble($this->branch(), [new RequestedService(ServiceId::fromInt(404))]);
    }

    public function testAServiceFromAnotherBranchIsRejectedAsUnknown(): void
    {
        // Branch-scoped resolution: probing ids can never reveal another
        // branch's catalogue.
        $theirs = $this->service('Exterior Wash', branchId: self::OTHER_BRANCH);

        $this->expectException(BookingLineAssemblyException::class);
        $this->expectExceptionMessage('not in branch 1');

        $this->assembler->assemble($this->branch(), [new RequestedService($theirs)]);
    }

    public function testARetiredServiceCannotBeBooked(): void
    {
        $id      = $this->service('Exterior Wash');
        $service = $this->services->get($id);
        $service->deactivate();

        $this->expectException(BookingLineAssemblyException::class);
        $this->expectExceptionMessage('is retired and cannot be added to a new booking');

        $this->assembler->assemble($this->branch(), [new RequestedService($id)]);
    }

    public function testOneRetiredServiceRejectsTheWholeRequest(): void
    {
        $good    = $this->service('Exterior Wash');
        $id      = $this->service('Interior Clean');
        $service = $this->services->get($id);
        $service->deactivate();

        $this->expectException(BookingLineAssemblyException::class);

        $this->assembler->assemble($this->branch(), [
            new RequestedService($good),
            new RequestedService($id),
        ]);
    }

    public function testARepeatedServiceIsRejected(): void
    {
        $id = $this->service('Exterior Wash');

        $this->expectException(BookingLineAssemblyException::class);
        $this->expectExceptionMessage('Use the quantity on a single line');

        $this->assembler->assemble($this->branch(), [
            new RequestedService($id),
            new RequestedService($id, 2),
        ]);
    }

    public function testEveryUnknownServiceIsNamedInTheError(): void
    {
        $this->expectException(BookingLineAssemblyException::class);
        $this->expectExceptionMessage('404, 405');

        $this->assembler->assemble($this->branch(), [
            new RequestedService(ServiceId::fromInt(404)),
            new RequestedService(ServiceId::fromInt(405)),
        ]);
    }

    // ---------------------------------------------------------------------
    // Delegation to the Domain
    // ---------------------------------------------------------------------

    public function testAnEmptyRequestYieldsNoLines(): void
    {
        // The "at least one line" rule belongs to Booking, which rejects this.
        $this->assertSame([], $this->assembler->assemble($this->branch(), []));
    }

    public function testAnEmptyRequestQueriesNothing(): void
    {
        $this->service('Exterior Wash');

        $this->assertSame([], $this->assembler->assemble($this->branch(), []));
    }

    public function testQuantityValidationIsLeftToTheDomain(): void
    {
        $id = $this->service('Exterior Wash');

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('at least one');

        $this->assembler->assemble($this->branch(), [new RequestedService($id, 0)]);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function branch(int $id = self::BRANCH): BranchId
    {
        return BranchId::fromInt($id);
    }

    private function service(
        string $name,
        int $branchId = self::BRANCH,
        int $minorUnits = 5000,
        int $duration = 30,
        string $currency = 'SAR',
    ): ServiceId {
        $service = Service::create(
            branchId: BranchId::fromInt($branchId),
            name: $name,
            price: Money::fromMinorUnits($minorUnits, Currency::fromCode($currency)),
            durationMinutes: $duration,
        );

        $this->services->save($service);

        return $service->requireId();
    }
}
