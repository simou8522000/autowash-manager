<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Vehicle;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Vehicle\Event\VehicleActivated;
use AutoWashManager\Domain\Vehicle\Event\VehicleCreated;
use AutoWashManager\Domain\Vehicle\Event\VehicleDeactivated;
use AutoWashManager\Domain\Vehicle\Event\VehicleOwnershipTransferred;
use AutoWashManager\Domain\Vehicle\Event\VehicleUpdated;
use AutoWashManager\Domain\Vehicle\Exception\OwnershipTransferException;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleStatus;
use AutoWashManager\Domain\Vehicle\VehicleType;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWashManager\Domain\Vehicle\Vehicle
 * @covers \AutoWashManager\Domain\Vehicle\VehicleStatus
 * @covers \AutoWashManager\Domain\Vehicle\VehicleType
 */
final class VehicleTest extends TestCase
{
    private function plate(string $value = 'ABC 1234'): PlateNumber
    {
        return PlateNumber::fromString($value);
    }

    private function newVehicle(): Vehicle
    {
        return Vehicle::register(
            branchId: BranchId::fromInt(1),
            customerId: CustomerId::fromInt(10),
            plate: $this->plate(),
            type: VehicleType::Car,
        );
    }

    private function persisted(): Vehicle
    {
        $vehicle = $this->newVehicle();
        $vehicle->assignId(VehicleId::fromInt(5));
        $vehicle->releaseEvents();

        return $vehicle;
    }

    // ---------------------------------------------------------------------
    // Creation
    // ---------------------------------------------------------------------

    public function testANewVehicleIsActiveAndUnpersisted(): void
    {
        $vehicle = $this->newVehicle();

        $this->assertTrue($vehicle->isActive());
        $this->assertFalse($vehicle->isPersisted());
        $this->assertSame(VehicleType::Car, $vehicle->type());
        $this->assertSame('ABC1234', $vehicle->plate()->comparable());
    }

    public function testCreationRecordsAVehicleCreatedEventWithoutPlate(): void
    {
        $events = $this->newVehicle()->releaseEvents();

        $this->assertCount(1, $events);
        $created = $events[0];
        $this->assertInstanceOf(VehicleCreated::class, $created);

        // The plate is personal data and must not appear in the payload.
        $payload = $created->payload();
        $this->assertSame(['vehicle_id', 'branch_id', 'customer_id', 'type'], array_keys($payload));
    }

    public function testCreatedEventGetsTheIdOnceAssigned(): void
    {
        $vehicle = $this->newVehicle();
        $vehicle->assignId(VehicleId::fromInt(42));

        $created = $vehicle->releaseEvents()[0];
        $this->assertInstanceOf(VehicleCreated::class, $created);
        $this->assertSame(42, $created->vehicleId);
    }

    public function testSpecificationFieldsAreStored(): void
    {
        $vehicle = Vehicle::register(
            BranchId::fromInt(1),
            CustomerId::fromInt(10),
            $this->plate(),
            VehicleType::Suv,
            vin: ' jh4-ku2  ',
            make: 'Toyota',
            model: 'Land Cruiser',
            modelYear: 2024,
            color: 'White',
        );

        $this->assertSame('JH4-KU2', $vehicle->vin(), 'VIN is upper-cased and whitespace-stripped.');
        $this->assertSame('Toyota', $vehicle->make());
        $this->assertSame('Land Cruiser', $vehicle->model());
        $this->assertSame(2024, $vehicle->modelYear());
        $this->assertSame('White', $vehicle->color());
    }

    /**
     * @dataProvider invalidYearProvider
     */
    public function testAnOutOfRangeModelYearIsRejected(int $year): void
    {
        $this->expectException(InvalidValueException::class);

        Vehicle::register(
            BranchId::fromInt(1),
            CustomerId::fromInt(10),
            $this->plate(),
            VehicleType::Car,
            modelYear: $year,
        );
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidYearProvider(): iterable
    {
        yield 'too old'    => [1899];
        yield 'too future' => [2101];
    }

    // ---------------------------------------------------------------------
    // Identity
    // ---------------------------------------------------------------------

    public function testAssigningIdTwiceIsRejected(): void
    {
        $vehicle = $this->newVehicle();
        $vehicle->assignId(VehicleId::fromInt(1));

        $this->expectException(InvalidValueException::class);
        $vehicle->assignId(VehicleId::fromInt(2));
    }

    public function testRequireIdThrowsBeforePersistence(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->newVehicle()->requireId();
    }

    // ---------------------------------------------------------------------
    // Branch immutability
    // ---------------------------------------------------------------------

    public function testBranchIsImmutable(): void
    {
        // There is deliberately no method to change a vehicle's branch.
        $vehicle = $this->newVehicle();

        $this->assertSame(1, $vehicle->branchId()->toInt());
        $this->assertFalse(method_exists($vehicle, 'changeBranch'));
        $this->assertFalse(method_exists($vehicle, 'setBranchId'));
    }

    public function testCustomerCannotBeChangedExceptThroughTransfer(): void
    {
        $vehicle = $this->persisted();

        // No direct setter exists; ownership only moves via transferOwnership().
        $this->assertFalse(method_exists($vehicle, 'setCustomerId'));
        $this->assertFalse(method_exists($vehicle, 'changeCustomer'));
        $this->assertTrue(method_exists($vehicle, 'transferOwnership'));
    }

    // ---------------------------------------------------------------------
    // Lifecycle
    // ---------------------------------------------------------------------

    public function testDeactivationChangesStatusAndRecordsEvent(): void
    {
        $vehicle = $this->persisted();

        $vehicle->deactivate();

        $this->assertSame(VehicleStatus::Inactive, $vehicle->status());
        $events = $vehicle->releaseEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(VehicleDeactivated::class, $events[0]);
    }

    public function testReactivationRecordsActivatedEvent(): void
    {
        $vehicle = $this->persisted();
        $vehicle->deactivate();
        $vehicle->releaseEvents();

        $vehicle->activate();

        $this->assertTrue($vehicle->isActive());
        $this->assertInstanceOf(VehicleActivated::class, $vehicle->releaseEvents()[0]);
    }

    public function testDeactivationIsIdempotent(): void
    {
        $vehicle = $this->persisted();
        $vehicle->deactivate();
        $vehicle->releaseEvents();

        $vehicle->deactivate();

        $this->assertSame([], $vehicle->releaseEvents());
    }

    // ---------------------------------------------------------------------
    // Plate change
    // ---------------------------------------------------------------------

    public function testChangingPlateRecordsAnUpdate(): void
    {
        $vehicle = $this->persisted();

        $vehicle->changePlate($this->plate('XYZ 9999'));

        $this->assertSame('XYZ9999', $vehicle->plate()->comparable());
        $event = $vehicle->releaseEvents()[0];
        $this->assertInstanceOf(VehicleUpdated::class, $event);
        $this->assertTrue($event->changed('plate'));
    }

    public function testChangingPlateToTheSameValueRecordsNothing(): void
    {
        $vehicle = $this->persisted();

        // Same car, different formatting — comparable form is unchanged.
        $vehicle->changePlate($this->plate('abc-1234'));

        $this->assertSame([], $vehicle->releaseEvents());
    }

    // ---------------------------------------------------------------------
    // Ownership transfer
    // ---------------------------------------------------------------------

    public function testTransferWithinTheSameBranchSucceeds(): void
    {
        $vehicle = $this->persisted();

        $vehicle->transferOwnership(CustomerId::fromInt(20), BranchId::fromInt(1));

        $this->assertSame(20, $vehicle->customerId()->toInt());
        $event = $vehicle->releaseEvents()[0];
        $this->assertInstanceOf(VehicleOwnershipTransferred::class, $event);
        $this->assertSame(10, $event->previousCustomerId);
        $this->assertSame(20, $event->newCustomerId);
    }

    public function testTransferToADifferentBranchIsRejected(): void
    {
        $vehicle = $this->persisted();

        $this->expectException(OwnershipTransferException::class);
        $this->expectExceptionMessageMatches('/share a branch/');

        $vehicle->transferOwnership(CustomerId::fromInt(20), BranchId::fromInt(2));
    }

    public function testTransferToTheSameOwnerRecordsNothing(): void
    {
        $vehicle = $this->persisted();

        $vehicle->transferOwnership(CustomerId::fromInt(10), BranchId::fromInt(1));

        $this->assertSame([], $vehicle->releaseEvents());
    }

    public function testOwnershipTransferIsNotCoalescedWithUpdates(): void
    {
        $vehicle = $this->persisted();

        $vehicle->changeType(VehicleType::Truck);
        $vehicle->transferOwnership(CustomerId::fromInt(20), BranchId::fromInt(1));

        $events = $vehicle->releaseEvents();
        // A distinct update event AND a distinct transfer event.
        $this->assertCount(2, $events);
        $this->assertInstanceOf(VehicleUpdated::class, $events[0]);
        $this->assertInstanceOf(VehicleOwnershipTransferred::class, $events[1]);
    }

    // ---------------------------------------------------------------------
    // Specification updates & coalescing
    // ---------------------------------------------------------------------

    public function testSpecificationChangesCoalesceIntoOneUpdate(): void
    {
        $vehicle = $this->persisted();

        $vehicle->changeSpecification('Honda', 'Civic', 2020, 'Blue');

        $events = $vehicle->releaseEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(VehicleUpdated::class, $events[0]);
        foreach (['make', 'model', 'model_year', 'color'] as $field) {
            $this->assertTrue($events[0]->changed($field));
        }
    }

    public function testNoOpSpecificationChangeRecordsNothing(): void
    {
        $vehicle = $this->persisted();
        $vehicle->changeSpecification('Honda', 'Civic', 2020, 'Blue');
        $vehicle->releaseEvents();

        $vehicle->changeSpecification('Honda', 'Civic', 2020, 'Blue');

        $this->assertSame([], $vehicle->releaseEvents());
    }

    public function testChangeTypeAndVin(): void
    {
        $vehicle = $this->persisted();

        $vehicle->changeType(VehicleType::Van);
        $vehicle->changeVin('1hgcm82633a004352');

        $event = $vehicle->releaseEvents()[0];
        $this->assertInstanceOf(VehicleUpdated::class, $event);
        $this->assertTrue($event->changed('type'));
        $this->assertTrue($event->changed('vin'));
        $this->assertSame('1HGCM82633A004352', $vehicle->vin());
    }

    // ---------------------------------------------------------------------
    // UTC & reconstitution
    // ---------------------------------------------------------------------

    public function testTimestampsAreStoredUtc(): void
    {
        $riyadh = new DateTimeImmutable('2026-08-03 15:00', new DateTimeZone('Asia/Riyadh'));

        $vehicle = Vehicle::register(
            BranchId::fromInt(1),
            CustomerId::fromInt(10),
            $this->plate(),
            VehicleType::Car,
            now: $riyadh,
        );

        $this->assertSame('UTC', $vehicle->createdAt()->getTimezone()->getName());
        $this->assertSame('12:00', $vehicle->createdAt()->format('H:i'));
    }

    public function testReconstituteRecordsNoEvents(): void
    {
        $vehicle = Vehicle::reconstitute(
            id: VehicleId::fromInt(5),
            branchId: BranchId::fromInt(1),
            customerId: CustomerId::fromInt(10),
            plate: $this->plate(),
            type: VehicleType::Car,
            vin: null,
            make: null,
            model: null,
            modelYear: null,
            color: null,
            status: VehicleStatus::Active,
            notes: null,
            createdAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
            updatedAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
        );

        $this->assertFalse($vehicle->hasRecordedEvents());
        $this->assertTrue($vehicle->isPersisted());
    }

    public function testUnknownTypeReconstitutesAsOther(): void
    {
        $this->assertSame(VehicleType::Other, VehicleType::fromStringOrOther('spaceship'));
    }
}
