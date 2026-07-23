<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Vehicle;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Vehicle\Event\VehicleCreated;
use AutoWashManager\Domain\Vehicle\Event\VehicleDeactivated;
use AutoWashManager\Domain\Vehicle\Exception\VehicleNotFoundException;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleType;
use AutoWashManager\Infrastructure\Persistence\Vehicle\VehicleMapper;
use AutoWashManager\Infrastructure\Persistence\Vehicle\WpdbVehicleRepository;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Integration tests for the vehicle repository against a real SQL engine.
 *
 * @covers \AutoWashManager\Infrastructure\Persistence\Vehicle\WpdbVehicleRepository
 * @covers \AutoWashManager\Database\Repository\AbstractRepository
 */
final class WpdbVehicleRepositoryIntegrationTest extends IntegrationTestCase
{
    private const BRANCH_A = 1;
    private const BRANCH_B = 2;

    private WpdbVehicleRepository $repository;
    private RecordingDispatcher $events;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createVehiclesTable();

        $this->events     = new RecordingDispatcher();
        $this->repository = new WpdbVehicleRepository(
            $this->wpdb,
            new NullLogger(),
            new VehicleMapper(),
            $this->events,
        );
    }

    // ---------------------------------------------------------------------
    // Persistence & hydration
    // ---------------------------------------------------------------------

    public function testSaveInsertsAndAssignsId(): void
    {
        $vehicle = $this->vehicle(self::BRANCH_A, 10, 'ABC 1234');

        $this->repository->save($vehicle);

        $this->assertTrue($vehicle->isPersisted());
        $this->assertGreaterThan(0, $vehicle->requireId()->toInt());
    }

    public function testRoundTripsAllFields(): void
    {
        $vehicle = Vehicle::register(
            BranchId::fromInt(self::BRANCH_A),
            CustomerId::fromInt(10),
            PlateNumber::fromString('ABC 1234'),
            VehicleType::Suv,
            vin: 'JH4KU2',
            make: 'Toyota',
            model: 'Land Cruiser',
            modelYear: 2024,
            color: 'White',
        );
        $this->repository->save($vehicle);

        $loaded = $this->repository->get($vehicle->requireId());

        $this->assertSame('ABC1234', $loaded->plate()->comparable());
        $this->assertSame(VehicleType::Suv, $loaded->type());
        $this->assertSame('JH4KU2', $loaded->vin());
        $this->assertSame('Toyota', $loaded->make());
        $this->assertSame(2024, $loaded->modelYear());
    }

    public function testTimestampsRoundTripAsUtc(): void
    {
        $created = new DateTimeImmutable('2026-08-01 09:30:00', new DateTimeZone('UTC'));
        $vehicle = Vehicle::register(
            BranchId::fromInt(self::BRANCH_A),
            CustomerId::fromInt(10),
            PlateNumber::fromString('ABC 1234'),
            VehicleType::Car,
            now: $created,
        );
        $this->repository->save($vehicle);

        $loaded = $this->repository->get($vehicle->requireId());

        $this->assertSame('UTC', $loaded->createdAt()->getTimezone()->getName());
        $this->assertSame('2026-08-01 09:30', $loaded->createdAt()->format('Y-m-d H:i'));
    }

    public function testUpdatePersistsWithoutInsertingARow(): void
    {
        $vehicle = $this->vehicle(self::BRANCH_A, 10, 'ABC 1234');
        $this->repository->save($vehicle);

        $vehicle->changeType(VehicleType::Truck);
        $this->repository->save($vehicle);

        $this->assertSame(1, $this->repository->countAll(BranchId::fromInt(self::BRANCH_A)));
        $this->assertSame(VehicleType::Truck, $this->repository->get($vehicle->requireId())->type());
    }

    // ---------------------------------------------------------------------
    // Plate lookup — active only
    // ---------------------------------------------------------------------

    public function testFindByPlateReturnsTheActiveVehicle(): void
    {
        $vehicle = $this->vehicle(self::BRANCH_A, 10, '0501-XYZ');
        $this->repository->save($vehicle);

        $found = $this->repository->findByPlate(
            BranchId::fromInt(self::BRANCH_A),
            PlateNumber::fromString('0501 xyz')
        );

        $this->assertNotNull($found);
        $this->assertTrue($found->requireId()->equals($vehicle->requireId()));
    }

    public function testFindByPlateIgnoresInactiveVehicles(): void
    {
        $vehicle = $this->vehicle(self::BRANCH_A, 10, 'ABC 1234');
        $this->repository->save($vehicle);
        $vehicle->deactivate();
        $this->repository->save($vehicle);

        $found = $this->repository->findByPlate(
            BranchId::fromInt(self::BRANCH_A),
            PlateNumber::fromString('ABC 1234')
        );

        $this->assertNull($found, 'A deactivated vehicle must not answer a plate lookup.');
    }

    /**
     * The mechanism behind plate re-use: a deactivated vehicle frees its plate.
     */
    public function testActivePlateExistsIgnoresInactiveAndTheExcludedVehicle(): void
    {
        $vehicle = $this->vehicle(self::BRANCH_A, 10, 'ABC 1234');
        $this->repository->save($vehicle);

        $branch = BranchId::fromInt(self::BRANCH_A);
        $plate  = PlateNumber::fromString('ABC 1234');

        $this->assertTrue($this->repository->activePlateExists($branch, $plate));
        $this->assertFalse($this->repository->activePlateExists($branch, $plate, $vehicle->requireId()));

        $vehicle->deactivate();
        $this->repository->save($vehicle);

        $this->assertFalse(
            $this->repository->activePlateExists($branch, $plate),
            'A deactivated vehicle must free its plate.'
        );
    }

    // ---------------------------------------------------------------------
    // Branch scoping
    // ---------------------------------------------------------------------

    public function testTheSamePlateAtTwoBranchesIsTwoVehicles(): void
    {
        $this->repository->save($this->vehicle(self::BRANCH_A, 10, 'ABC 1234'));
        $this->repository->save($this->vehicle(self::BRANCH_B, 20, 'ABC 1234'));

        $this->assertSame(1, $this->repository->countAll(BranchId::fromInt(self::BRANCH_A)));
        $this->assertSame(1, $this->repository->countAll(BranchId::fromInt(self::BRANCH_B)));
    }

    public function testFindByPlateIsBranchScoped(): void
    {
        $this->repository->save($this->vehicle(self::BRANCH_A, 10, 'ABC 1234'));

        $atB = $this->repository->findByPlate(
            BranchId::fromInt(self::BRANCH_B),
            PlateNumber::fromString('ABC 1234')
        );

        $this->assertNull($atB, 'Branch B must not see branch A vehicles.');
    }

    public function testFindForCustomerIsScopedToBranchAndCustomer(): void
    {
        $this->repository->save($this->vehicle(self::BRANCH_A, 10, 'AAA 1'));
        $this->repository->save($this->vehicle(self::BRANCH_A, 10, 'AAA 2'));
        $this->repository->save($this->vehicle(self::BRANCH_A, 99, 'BBB 1'));

        $branch = BranchId::fromInt(self::BRANCH_A);
        $forTen = $this->repository->findForCustomer($branch, CustomerId::fromInt(10), Pagination::firstPage());

        $this->assertSame(2, $forTen->total);
        $this->assertSame(2, $this->repository->countForCustomer($branch, CustomerId::fromInt(10)));
    }

    public function testSearchMatchesPlateMakeAndModelButNotColour(): void
    {
        $withMake = Vehicle::register(
            BranchId::fromInt(self::BRANCH_A),
            CustomerId::fromInt(10),
            PlateNumber::fromString('AAA 111'),
            VehicleType::Car,
            make: 'Toyota',
            color: 'Crimson',
        );
        $this->repository->save($withMake);
        $this->repository->save($this->vehicle(self::BRANCH_A, 10, 'ZZZ 999'));

        $branch = BranchId::fromInt(self::BRANCH_A);

        $this->assertSame(1, $this->repository->search($branch, 'Toyota', Pagination::firstPage())->total);
        $this->assertSame(1, $this->repository->search($branch, 'AAA', Pagination::firstPage())->total);
        // Colour is deliberately not searched.
        $this->assertSame(0, $this->repository->search($branch, 'Crimson', Pagination::firstPage())->total);
    }

    public function testFindActiveExcludesInactive(): void
    {
        $this->repository->save($this->vehicle(self::BRANCH_A, 10, 'ACT 1'));
        $inactive = $this->vehicle(self::BRANCH_A, 10, 'INA 1');
        $this->repository->save($inactive);
        $inactive->deactivate();
        $this->repository->save($inactive);

        $branch = BranchId::fromInt(self::BRANCH_A);
        $this->assertSame(1, $this->repository->countActive($branch));
        $this->assertSame(2, $this->repository->countAll($branch));
    }

    // ---------------------------------------------------------------------
    // Surrogate-key lookups
    // ---------------------------------------------------------------------

    public function testFindReturnsNullAndGetThrowsWhenMissing(): void
    {
        $this->assertNull($this->repository->find(VehicleId::fromInt(999)));

        $this->expectException(VehicleNotFoundException::class);
        $this->repository->get(VehicleId::fromInt(999));
    }

    // ---------------------------------------------------------------------
    // Events
    // ---------------------------------------------------------------------

    public function testSaveDispatchesCreatedEventWithGeneratedId(): void
    {
        $vehicle = $this->vehicle(self::BRANCH_A, 10, 'ABC 1234');

        $this->repository->save($vehicle);

        $created = $this->events->dispatched[0];
        $this->assertInstanceOf(VehicleCreated::class, $created);
        $this->assertSame($vehicle->requireId()->toInt(), $created->vehicleId);
    }

    public function testUpdateDispatchesDeactivatedEvent(): void
    {
        $vehicle = $this->vehicle(self::BRANCH_A, 10, 'ABC 1234');
        $this->repository->save($vehicle);
        $this->events->dispatched = [];

        $vehicle->deactivate();
        $this->repository->save($vehicle);

        $this->assertSame([VehicleDeactivated::class], $this->events->dispatchedClasses());
    }

    private function vehicle(int $branch, int $customer, string $plate): Vehicle
    {
        return Vehicle::register(
            BranchId::fromInt($branch),
            CustomerId::fromInt($customer),
            PlateNumber::fromString($plate),
            VehicleType::Car,
        );
    }
}
