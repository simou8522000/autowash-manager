<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Vehicle;

use AutoWashManager\Application\Vehicle\Command\ChangeVehiclePlate;
use AutoWashManager\Application\Vehicle\Command\DeactivateVehicle;
use AutoWashManager\Application\Vehicle\Command\RegisterVehicle;
use AutoWashManager\Application\Vehicle\Command\TransferVehicleOwnership;
use AutoWashManager\Application\Vehicle\Exception\VehicleValidationException;
use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Core\Event\DeferringEventDispatcher;
use AutoWashManager\Database\Transaction\TransactionManager;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Customer\Name\PersonName;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Vehicle\Event\VehicleCreated;
use AutoWashManager\Domain\Vehicle\Event\VehicleOwnershipTransferred;
use AutoWashManager\Domain\Vehicle\Exception\OwnershipTransferException;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleType;
use AutoWashManager\Infrastructure\Persistence\Customer\CustomerMapper;
use AutoWashManager\Infrastructure\Persistence\Customer\WpdbCustomerRepository;
use AutoWashManager\Infrastructure\Persistence\Vehicle\VehicleMapper;
use AutoWashManager\Infrastructure\Persistence\Vehicle\WpdbVehicleRepository;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;

/**
 * Integration tests for the Vehicle application service.
 *
 * Wires the service with real collaborators — real repositories, a real
 * TransactionManager, and a real DeferringEventDispatcher — over a real SQLite
 * database. This is where the application-layer responsibilities are proven:
 * cross-aggregate orchestration, the duplicate-active-plate rule, and
 * transaction-bounded post-commit event dispatch.
 *
 * @covers \AutoWashManager\Application\Vehicle\VehicleService
 */
final class VehicleServiceIntegrationTest extends IntegrationTestCase
{
    private const BRANCH_A = 1;
    private const BRANCH_B = 2;

    private VehicleService $service;
    private WpdbVehicleRepository $vehicles;
    private RecordingDispatcher $committed;

    private CustomerId $ownerA;
    private CustomerId $secondOwnerA;
    private CustomerId $ownerB;

    protected function setUp(): void
    {
        parent::setUp();

        // The inner dispatcher records what actually reaches listeners — i.e.
        // what was released AFTER commit. The deferring dispatcher buffers until
        // the transaction manager flushes it.
        $this->committed = new RecordingDispatcher();
        $dispatcher      = new DeferringEventDispatcher($this->committed);

        $logger         = new NullLogger();
        $customers      = new WpdbCustomerRepository($this->wpdb, $logger, new CustomerMapper(), $dispatcher);
        $this->vehicles = new WpdbVehicleRepository($this->wpdb, $logger, new VehicleMapper(), $dispatcher);
        $transactions   = new TransactionManager($this->wpdb, $dispatcher, $logger);

        $this->service = new VehicleService($this->vehicles, $customers, $transactions);

        $this->ownerA       = $this->makeCustomer($customers, self::BRANCH_A, '0500000010');
        $this->secondOwnerA = $this->makeCustomer($customers, self::BRANCH_A, '0500000020');
        $this->ownerB       = $this->makeCustomer($customers, self::BRANCH_B, '0500000030');

        // Discard the customers' own creation events so assertions see only
        // vehicle events.
        $this->committed->dispatched = [];
    }

    // ---------------------------------------------------------------------
    // Registration
    // ---------------------------------------------------------------------

    public function testRegisterCreatesAVehicleForTheOwnersBranch(): void
    {
        $id = $this->register($this->ownerA, 'ABC 1234');

        $vehicle = $this->vehicles->get($id);
        $this->assertSame(self::BRANCH_A, $vehicle->branchId()->toInt(), 'The vehicle inherits its owner branch.');
        $this->assertSame($this->ownerA->toInt(), $vehicle->customerId()->toInt());
    }

    /**
     * Post-commit dispatch: the created event reaches the inner (real) dispatcher
     * only after the transaction commits. If the deferring dispatcher were not
     * flushed on commit, nothing would have arrived.
     */
    public function testRegistrationDispatchesTheCreatedEventAfterCommit(): void
    {
        $id = $this->register($this->ownerA, 'ABC 1234');

        $this->assertCount(1, $this->committed->dispatched);
        $created = $this->committed->dispatched[0];
        $this->assertInstanceOf(VehicleCreated::class, $created);
        $this->assertSame($id->toInt(), $created->vehicleId);
    }

    public function testRegisteringForAMissingCustomerThrows(): void
    {
        $this->expectException(CustomerNotFoundException::class);

        $this->register(CustomerId::fromInt(9999), 'ABC 1234');
    }

    // ---------------------------------------------------------------------
    // Duplicate active plate — the application-enforced rule
    // ---------------------------------------------------------------------

    public function testTwoActiveVehiclesCannotShareAPlateAtOneBranch(): void
    {
        $this->register($this->ownerA, 'ABC 1234');

        $this->expectException(VehicleValidationException::class);
        $this->expectExceptionMessageMatches('/already exists at this branch/');

        // Same plate, different formatting, same branch.
        $this->register($this->secondOwnerA, 'abc-1234');
    }

    public function testNoVehicleIsCreatedWhenTheDuplicateRuleRejects(): void
    {
        $this->register($this->ownerA, 'ABC 1234');

        try {
            $this->register($this->secondOwnerA, 'ABC 1234');
            $this->fail('Expected a VehicleValidationException.');
        } catch (VehicleValidationException) {
            // Expected.
        }

        $this->assertSame(1, $this->vehicles->countAll(BranchId::fromInt(self::BRANCH_A)));
    }

    /**
     * The plate rule is per-branch: the same plate at a different branch is fine.
     */
    public function testTheSamePlateIsAllowedAtADifferentBranch(): void
    {
        $this->register($this->ownerA, 'ABC 1234');
        $this->register($this->ownerB, 'ABC 1234');

        $this->assertSame(1, $this->vehicles->countAll(BranchId::fromInt(self::BRANCH_A)));
        $this->assertSame(1, $this->vehicles->countAll(BranchId::fromInt(self::BRANCH_B)));
    }

    /**
     * Plate re-use: deactivating a vehicle frees its plate for a new one.
     */
    public function testADeactivatedVehicleFreesItsPlateForReRegistration(): void
    {
        $firstId = $this->register($this->ownerA, 'ABC 1234');
        $this->service->deactivate(new DeactivateVehicle($firstId));

        // Same plate can now be registered on a new car.
        $secondId = $this->register($this->secondOwnerA, 'ABC 1234');

        $this->assertNotSame($firstId->toInt(), $secondId->toInt());
        $this->assertSame(1, $this->vehicles->countActive(BranchId::fromInt(self::BRANCH_A)));
    }

    // ---------------------------------------------------------------------
    // Plate change
    // ---------------------------------------------------------------------

    public function testChangePlateToAFreePlateSucceeds(): void
    {
        $id = $this->register($this->ownerA, 'ABC 1234');

        $this->service->changePlate(new ChangeVehiclePlate($id, PlateNumber::fromString('XYZ 9999')));

        $this->assertSame('XYZ9999', $this->vehicles->get($id)->plate()->comparable());
    }

    public function testChangePlateToAnActivePlateIsRejected(): void
    {
        $this->register($this->ownerA, 'ABC 1234');
        $second = $this->register($this->secondOwnerA, 'XYZ 9999');

        $this->expectException(VehicleValidationException::class);

        $this->service->changePlate(new ChangeVehiclePlate($second, PlateNumber::fromString('ABC 1234')));
    }

    // ---------------------------------------------------------------------
    // Ownership transfer
    // ---------------------------------------------------------------------

    public function testTransferWithinBranchSucceedsAndDispatchesTheEvent(): void
    {
        $id = $this->register($this->ownerA, 'ABC 1234');
        $this->committed->dispatched = [];

        $this->service->transferOwnership(new TransferVehicleOwnership($id, $this->secondOwnerA));

        $this->assertSame($this->secondOwnerA->toInt(), $this->vehicles->get($id)->customerId()->toInt());
        $this->assertContains(VehicleOwnershipTransferred::class, $this->committed->dispatchedClasses());
    }

    public function testTransferToAnOwnerAtADifferentBranchIsRejected(): void
    {
        $id = $this->register($this->ownerA, 'ABC 1234');

        $this->expectException(OwnershipTransferException::class);

        // ownerB belongs to branch B; the vehicle is at branch A.
        $this->service->transferOwnership(new TransferVehicleOwnership($id, $this->ownerB));
    }

    public function testTransferToAMissingCustomerThrows(): void
    {
        $id = $this->register($this->ownerA, 'ABC 1234');

        $this->expectException(CustomerNotFoundException::class);

        $this->service->transferOwnership(new TransferVehicleOwnership($id, CustomerId::fromInt(9999)));
    }

    private function register(CustomerId $owner, string $plate): VehicleId
    {
        return $this->service->register(
            new RegisterVehicle($owner, PlateNumber::fromString($plate), VehicleType::Car)
        );
    }

    private function makeCustomer(WpdbCustomerRepository $repo, int $branch, string $phone): CustomerId
    {
        $customer = Customer::create(
            BranchId::fromInt($branch),
            PersonName::of('Owner', (string) $branch),
            PhoneNumber::fromInput($phone, '966'),
        );
        $repo->save($customer);

        return $customer->requireId();
    }
}
