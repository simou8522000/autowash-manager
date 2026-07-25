<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Vehicle;

use AutoWashManager\Application\Vehicle\Command\ActivateVehicle;
use AutoWashManager\Application\Vehicle\Command\ChangeVehiclePlate;
use AutoWashManager\Application\Vehicle\Command\DeactivateVehicle;
use AutoWashManager\Application\Vehicle\Command\RegisterVehicle;
use AutoWashManager\Application\Vehicle\Command\TransferVehicleOwnership;
use AutoWashManager\Application\Vehicle\Command\UpdateVehicleDetails;
use AutoWashManager\Application\Vehicle\Exception\VehicleValidationException;
use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Customer\Name\PersonName;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Vehicle\Event\VehicleActivated;
use AutoWashManager\Domain\Vehicle\Event\VehicleCreated;
use AutoWashManager\Domain\Vehicle\Event\VehicleDeactivated;
use AutoWashManager\Domain\Vehicle\Event\VehicleOwnershipTransferred;
use AutoWashManager\Domain\Vehicle\Event\VehicleUpdated;
use AutoWashManager\Domain\Vehicle\Exception\OwnershipTransferException;
use AutoWashManager\Domain\Vehicle\Exception\VehicleNotFoundException;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleType;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeCustomerRepository;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use AutoWashManager\Tests\Unit\Application\Vehicle\Support\FakeVehicleRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The application service's own responsibilities: cross-aggregate orchestration,
 * the duplicate-active-plate rule, and transaction boundaries.
 *
 * Aggregate-internal rules are NOT re-tested here — they belong to the Domain
 * suite. What is asserted is that the service delegates to the aggregate and
 * neither duplicates nor bypasses it.
 *
 * The plate assertions carry most of the weight. It is the one rule this service
 * owns, it is deliberately NOT backed by a database constraint, and its
 * active-only qualifier is what makes legitimate plate re-use possible — so
 * getting it wrong either blocks an ordinary re-registration or lets two live
 * cars share a plate.
 *
 * The service reads customers through the Booking suite's read-only fake, which
 * is all it needs: it only ever calls get() on that repository.
 *
 * @covers \AutoWashManager\Application\Vehicle\VehicleService
 */
final class VehicleServiceTest extends TestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;

    private const OWNER = 10;
    private const SECOND_OWNER = 11;
    private const OWNER_ELSEWHERE = 20;

    private VehicleService $service;
    private FakeVehicleRepository $vehicles;
    private FakeCustomerRepository $customers;
    private FakeTransaction $transaction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transaction = new FakeTransaction();
        $this->vehicles    = new FakeVehicleRepository($this->transaction);
        $this->customers   = new FakeCustomerRepository();

        $this->customers->add($this->customer(self::OWNER, self::BRANCH));
        $this->customers->add($this->customer(self::SECOND_OWNER, self::BRANCH));
        $this->customers->add($this->customer(self::OWNER_ELSEWHERE, self::OTHER_BRANCH));

        $this->service = new VehicleService(
            $this->vehicles,
            $this->customers,
            $this->transaction,
        );
    }

    // ---------------------------------------------------------------------
    // Registration
    // ---------------------------------------------------------------------

    public function testRegisterReturnsTheAssignedIdentifier(): void
    {
        $this->assertSame(1, $this->service->register($this->registerCommand())->toInt());
    }

    public function testRegisterPersistsAnActiveVehicle(): void
    {
        $id      = $this->service->register($this->registerCommand());
        $vehicle = $this->vehicles->get($id);

        $this->assertSame('ABC 1234', $vehicle->plate()->display());
        $this->assertSame(VehicleType::Car, $vehicle->type());
        $this->assertTrue($vehicle->isActive());
    }

    public function testTheBranchIsTakenFromTheOwnerNotTheCaller(): void
    {
        // A vehicle has no branch of its own to state: it belongs wherever its
        // owner does. The command carries no branch at all.
        $id = $this->service->register($this->registerCommand(owner: self::OWNER_ELSEWHERE));

        $this->assertSame(self::OTHER_BRANCH, $this->vehicles->get($id)->branchId()->toInt());
    }

    public function testRegisterIsRefusedForAnOwnerThatDoesNotExist(): void
    {
        $this->expectException(CustomerNotFoundException::class);

        $this->service->register($this->registerCommand(owner: 9999));
    }

    public function testNothingIsWrittenWhenTheOwnerIsMissing(): void
    {
        try {
            $this->service->register($this->registerCommand(owner: 9999));
        } catch (CustomerNotFoundException) {
            // expected
        }

        $this->assertSame(0, $this->vehicles->saveCount);
        $this->assertSame(0, $this->transaction->started);
    }

    // ---------------------------------------------------------------------
    // The duplicate-active-plate rule
    // ---------------------------------------------------------------------

    public function testASecondActiveVehicleCannotTakeAPlate(): void
    {
        $this->service->register($this->registerCommand());

        $this->expectException(VehicleValidationException::class);

        $this->service->register($this->registerCommand(owner: self::SECOND_OWNER));
    }

    public function testTheDuplicateIsRefusedBeforeAnythingIsWritten(): void
    {
        $this->service->register($this->registerCommand());

        $savesBefore = $this->vehicles->saveCount;

        try {
            $this->service->register($this->registerCommand(owner: self::SECOND_OWNER));
        } catch (VehicleValidationException) {
            // expected
        }

        $this->assertSame($savesBefore, $this->vehicles->saveCount);
    }

    public function testThePlateRuleComparesNormalisedForms(): void
    {
        // "abc-1234" and "ABC 1234" are the same plate to a human and must be the
        // same plate to the rule.
        $this->service->register($this->registerCommand());

        $this->expectException(VehicleValidationException::class);

        $this->service->register($this->registerCommand(owner: self::SECOND_OWNER, plate: 'abc-1234'));
    }

    public function testTheSamePlateMayExistAtAnotherBranch(): void
    {
        // The rule is per-branch: two locations may each have a car on the same
        // plate without either being wrong.
        $this->service->register($this->registerCommand());

        $id = $this->service->register($this->registerCommand(owner: self::OWNER_ELSEWHERE));

        $this->assertSame(self::OTHER_BRANCH, $this->vehicles->get($id)->branchId()->toInt());
    }

    public function testDeactivatingReleasesThePlateForReuse(): void
    {
        // This is the whole reason the rule is active-only and not a database
        // constraint: a plate transferred to a new car must be registrable.
        $first = $this->service->register($this->registerCommand());
        $this->service->deactivate(new DeactivateVehicle($first));

        $second = $this->service->register($this->registerCommand(owner: self::SECOND_OWNER));

        $this->assertSame('ABC 1234', $this->vehicles->get($second)->plate()->display());
    }

    // ---------------------------------------------------------------------
    // Re-plating
    // ---------------------------------------------------------------------

    public function testAVehicleCanBeRePlated(): void
    {
        $id = $this->service->register($this->registerCommand());

        $this->service->changePlate(new ChangeVehiclePlate($id, PlateNumber::fromString('XYZ 9999')));

        $this->assertSame('XYZ 9999', $this->vehicles->get($id)->plate()->display());
    }

    public function testARePlateCannotTakeALivePlate(): void
    {
        $this->service->register($this->registerCommand());
        $second = $this->service->register(
            $this->registerCommand(owner: self::SECOND_OWNER, plate: 'XYZ 9999')
        );

        $this->expectException(VehicleValidationException::class);

        $this->service->changePlate(new ChangeVehiclePlate($second, PlateNumber::fromString('ABC 1234')));
    }

    public function testAVehicleDoesNotConflictWithItsOwnPlate(): void
    {
        // The check excludes the vehicle being changed, so re-submitting the
        // current plate must not be refused on the grounds that it holds it.
        $id = $this->service->register($this->registerCommand());

        $this->service->changePlate(new ChangeVehiclePlate($id, PlateNumber::fromString('ABC 1234')));

        $this->assertSame('ABC 1234', $this->vehicles->get($id)->plate()->display());
    }

    public function testAnInactiveVehicleMayBeRePlatedOntoALivePlate(): void
    {
        // The rule is about two ACTIVE vehicles. An inactive record sharing a
        // plate with a live one is not a conflict; the conflict would only arise
        // when it tries to come back, which activate() checks.
        $inactive = $this->service->register($this->registerCommand());
        $this->service->deactivate(new DeactivateVehicle($inactive));

        $this->service->register($this->registerCommand(owner: self::SECOND_OWNER, plate: 'XYZ 9999'));

        $this->service->changePlate(new ChangeVehiclePlate($inactive, PlateNumber::fromString('XYZ 9999')));

        $this->assertSame('XYZ 9999', $this->vehicles->get($inactive)->plate()->display());
    }

    public function testRePlatingAMissingVehicleIsRefused(): void
    {
        $this->expectException(VehicleNotFoundException::class);

        $this->service->changePlate(
            new ChangeVehiclePlate(VehicleId::fromInt(404), PlateNumber::fromString('XYZ 9999'))
        );
    }

    // ---------------------------------------------------------------------
    // Ownership transfer
    // ---------------------------------------------------------------------

    public function testOwnershipCanBeTransferredWithinABranch(): void
    {
        $id = $this->service->register($this->registerCommand());

        $this->service->transferOwnership(
            new TransferVehicleOwnership($id, CustomerId::fromInt(self::SECOND_OWNER))
        );

        $this->assertSame(self::SECOND_OWNER, $this->vehicles->get($id)->customerId()->toInt());
    }

    public function testACrossBranchTransferIsRefused(): void
    {
        $id = $this->service->register($this->registerCommand());

        $this->expectException(OwnershipTransferException::class);

        $this->service->transferOwnership(
            new TransferVehicleOwnership($id, CustomerId::fromInt(self::OWNER_ELSEWHERE))
        );
    }

    public function testNothingIsWrittenWhenATransferIsRefused(): void
    {
        $id = $this->service->register($this->registerCommand());

        $savesBefore = $this->vehicles->saveCount;

        try {
            $this->service->transferOwnership(
                new TransferVehicleOwnership($id, CustomerId::fromInt(self::OWNER_ELSEWHERE))
            );
        } catch (OwnershipTransferException) {
            // expected
        }

        $this->assertSame($savesBefore, $this->vehicles->saveCount);
    }

    public function testTransferringToAMissingOwnerIsRefused(): void
    {
        $id = $this->service->register($this->registerCommand());

        $this->expectException(CustomerNotFoundException::class);

        $this->service->transferOwnership(new TransferVehicleOwnership($id, CustomerId::fromInt(9999)));
    }

    public function testATransferEmitsItsOwnEventNotAnUpdate(): void
    {
        // "This car changed hands" is a different fact from "this car's colour
        // was corrected", and the aggregate keeps them apart deliberately.
        $id = $this->service->register($this->registerCommand());
        $this->vehicles->released = [];

        $this->service->transferOwnership(
            new TransferVehicleOwnership($id, CustomerId::fromInt(self::SECOND_OWNER))
        );

        $this->assertSame([VehicleOwnershipTransferred::class], $this->vehicles->releasedClasses());
    }

    public function testTransferringToTheCurrentOwnerWritesNothing(): void
    {
        $id = $this->service->register($this->registerCommand());

        $savesBefore = $this->vehicles->saveCount;

        $this->service->transferOwnership(
            new TransferVehicleOwnership($id, CustomerId::fromInt(self::OWNER))
        );

        $this->assertSame($savesBefore, $this->vehicles->saveCount);
    }

    // ---------------------------------------------------------------------
    // updateDetails
    // ---------------------------------------------------------------------

    public function testDetailsAreUpdated(): void
    {
        $id = $this->service->register($this->registerCommand());

        $this->service->updateDetails(new UpdateVehicleDetails(
            vehicleId: $id,
            type: VehicleType::Suv,
            vin: '1HGCM82633A004352',
            make: 'Toyota',
            model: 'Land Cruiser',
            modelYear: 2021,
            color: 'White',
            notes: 'Fleet vehicle.',
        ));

        $vehicle = $this->vehicles->get($id);

        $this->assertSame(VehicleType::Suv, $vehicle->type());
        $this->assertSame('1HGCM82633A004352', $vehicle->vin());
        $this->assertSame('Toyota', $vehicle->make());
        $this->assertSame('Land Cruiser', $vehicle->model());
        $this->assertSame(2021, $vehicle->modelYear());
        $this->assertSame('White', $vehicle->color());
        $this->assertSame('Fleet vehicle.', $vehicle->notes());
    }

    public function testAMultiFieldEditCostsOneWrite(): void
    {
        // The point of bundling four aggregate mutators into one command: an
        // operator saved once, so the service writes once.
        $id = $this->service->register($this->registerCommand());

        $savesBefore = $this->vehicles->saveCount;

        $this->service->updateDetails(new UpdateVehicleDetails(
            vehicleId: $id,
            type: VehicleType::Suv,
            vin: '1HGCM82633A004352',
            make: 'Toyota',
            model: 'Land Cruiser',
            modelYear: 2021,
            color: 'White',
            notes: 'Fleet vehicle.',
        ));

        $this->assertSame($savesBefore + 1, $this->vehicles->saveCount);
    }

    public function testAMultiFieldEditProducesOneUpdateEvent(): void
    {
        // The aggregate coalesces consecutive changes, so one save must not
        // announce five separate updates.
        $id = $this->service->register($this->registerCommand());
        $this->vehicles->released = [];

        $this->service->updateDetails(new UpdateVehicleDetails(
            vehicleId: $id,
            type: VehicleType::Suv,
            vin: '1HGCM82633A004352',
            make: 'Toyota',
            model: 'Land Cruiser',
            modelYear: 2021,
            color: 'White',
            notes: 'Fleet vehicle.',
        ));

        $this->assertSame([VehicleUpdated::class], $this->vehicles->releasedClasses());
    }

    public function testDetailsCanBeCleared(): void
    {
        // A null means "not held", and clearing an existing value is a real
        // change the aggregate records.
        $id = $this->service->register($this->registerCommand());

        $this->service->updateDetails(new UpdateVehicleDetails(
            vehicleId: $id,
            type: VehicleType::Car,
            make: 'Toyota',
        ));

        $this->service->updateDetails(new UpdateVehicleDetails($id, VehicleType::Car));

        $this->assertNull($this->vehicles->get($id)->make());
    }

    public function testUpdateDetailsCannotMoveAVehicleBetweenOwners(): void
    {
        // Structural: ownership is a business event with its own command and its
        // own domain event, so the details command has no field for an owner.
        $this->assertFalse(
            property_exists(
                new UpdateVehicleDetails(VehicleId::fromInt(1), VehicleType::Car),
                'customerId'
            )
        );
    }

    public function testUpdateDetailsCannotRePlate(): void
    {
        // Structural: the plate can be refused, so it travels as its own command.
        $this->assertFalse(
            property_exists(
                new UpdateVehicleDetails(VehicleId::fromInt(1), VehicleType::Car),
                'plate'
            )
        );
    }

    public function testAnInvalidModelYearIsRefused(): void
    {
        $id = $this->service->register($this->registerCommand());

        $this->expectException(InvalidValueException::class);

        $this->service->updateDetails(
            new UpdateVehicleDetails($id, VehicleType::Car, modelYear: 1200)
        );
    }

    public function testUpdatingAMissingVehicleIsRefused(): void
    {
        $this->expectException(VehicleNotFoundException::class);

        $this->service->updateDetails(new UpdateVehicleDetails(VehicleId::fromInt(404), VehicleType::Car));
    }

    // ---------------------------------------------------------------------
    // Activation and deactivation
    // ---------------------------------------------------------------------

    public function testAVehicleCanBeDeactivated(): void
    {
        $id = $this->service->register($this->registerCommand());

        $this->service->deactivate(new DeactivateVehicle($id));

        $this->assertFalse($this->vehicles->get($id)->isActive());
    }

    public function testADeactivatedVehicleCanBeReactivated(): void
    {
        $id = $this->service->register($this->registerCommand());
        $this->service->deactivate(new DeactivateVehicle($id));

        $this->service->activate(new ActivateVehicle($id));

        $this->assertTrue($this->vehicles->get($id)->isActive());
    }

    public function testReactivationIsRefusedWhenThePlateWasTakenMeanwhile(): void
    {
        // The direct consequence of the plate being released on deactivation.
        $first = $this->service->register($this->registerCommand());
        $this->service->deactivate(new DeactivateVehicle($first));

        $this->service->register($this->registerCommand(owner: self::SECOND_OWNER));

        $this->expectException(VehicleValidationException::class);

        $this->service->activate(new ActivateVehicle($first));
    }

    public function testNothingIsWrittenWhenReactivationIsRefused(): void
    {
        $first = $this->service->register($this->registerCommand());
        $this->service->deactivate(new DeactivateVehicle($first));
        $this->service->register($this->registerCommand(owner: self::SECOND_OWNER));

        $savesBefore = $this->vehicles->saveCount;

        try {
            $this->service->activate(new ActivateVehicle($first));
        } catch (VehicleValidationException) {
            // expected
        }

        $this->assertSame($savesBefore, $this->vehicles->saveCount);
    }

    public function testStatusChangesAnnounceThemselves(): void
    {
        $id = $this->service->register($this->registerCommand());
        $this->vehicles->released = [];

        $this->service->deactivate(new DeactivateVehicle($id));
        $this->service->activate(new ActivateVehicle($id));

        $this->assertSame(
            [VehicleDeactivated::class, VehicleActivated::class],
            $this->vehicles->releasedClasses()
        );
    }

    // ---------------------------------------------------------------------
    // persistIfChanged
    // ---------------------------------------------------------------------

    public function testAnUnchangedDetailEditIsNotWritten(): void
    {
        $id = $this->service->register($this->registerCommand());

        $savesBefore = $this->vehicles->saveCount;

        $this->service->updateDetails(new UpdateVehicleDetails($id, VehicleType::Car));

        $this->assertSame($savesBefore, $this->vehicles->saveCount);
    }

    public function testAnUnchangedPlateIsNotWritten(): void
    {
        $id = $this->service->register($this->registerCommand());

        $savesBefore = $this->vehicles->saveCount;

        $this->service->changePlate(new ChangeVehiclePlate($id, PlateNumber::fromString('ABC 1234')));

        $this->assertSame($savesBefore, $this->vehicles->saveCount);
    }

    public function testDeactivatingAnAlreadyInactiveVehicleWritesNothing(): void
    {
        $id = $this->service->register($this->registerCommand());
        $this->service->deactivate(new DeactivateVehicle($id));

        $savesBefore = $this->vehicles->saveCount;

        $this->service->deactivate(new DeactivateVehicle($id));

        $this->assertSame($savesBefore, $this->vehicles->saveCount);
    }

    public function testActivatingAnAlreadyActiveVehicleWritesNothing(): void
    {
        $id = $this->service->register($this->registerCommand());

        $savesBefore = $this->vehicles->saveCount;

        $this->service->activate(new ActivateVehicle($id));

        $this->assertSame($savesBefore, $this->vehicles->saveCount);
    }

    public function testTheSingleFieldMutatorsAlsoSkipANoOpWrite(): void
    {
        // They share persistIfChanged() with the command API, so the guard
        // cannot hold on one path and not the other.
        $id = $this->service->register($this->registerCommand());

        $savesBefore = $this->vehicles->saveCount;

        $this->service->changeType($id, VehicleType::Car);
        $this->service->changeNotes($id, null);
        $this->service->changeVin($id, null);
        $this->service->updateSpecification($id, null, null, null, null);

        $this->assertSame($savesBefore, $this->vehicles->saveCount);
    }

    public function testTheSingleFieldMutatorsStillWrite(): void
    {
        $id = $this->service->register($this->registerCommand());

        $this->service->changeType($id, VehicleType::Truck);

        $this->assertSame(VehicleType::Truck, $this->vehicles->get($id)->type());
    }

    // ---------------------------------------------------------------------
    // Transactions and events
    // ---------------------------------------------------------------------

    public function testEveryWriteHappensInsideATransaction(): void
    {
        $this->service->register($this->registerCommand());

        $this->assertSame([true], $this->vehicles->activeDuringSave);
        $this->assertSame(1, $this->transaction->committed);
    }

    public function testAFailedWriteRollsBackAndReThrows(): void
    {
        $this->vehicles->failOnSave = new RuntimeException('database is on fire');

        try {
            $this->service->register($this->registerCommand());
            self::fail('The repository failure must propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('database is on fire', $e->getMessage());
        }

        $this->assertSame(1, $this->transaction->started);
        $this->assertSame(0, $this->transaction->committed);
        $this->assertSame(1, $this->transaction->rolledBack);
        $this->assertFalse($this->transaction->active);
    }

    public function testNoEventsEscapeWhenTheWriteFails(): void
    {
        $this->vehicles->failOnSave = new RuntimeException('nope');

        try {
            $this->service->register($this->registerCommand());
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame([], $this->vehicles->released);
    }

    public function testTheServiceItselfDispatchesNothing(): void
    {
        // No dispatcher is injected: every event reaches the outside world
        // through the repository, after the write (ADR-010).
        $this->service->register($this->registerCommand());

        $this->assertSame([VehicleCreated::class], $this->vehicles->releasedClasses());
    }

    // ---------------------------------------------------------------------
    // Reading
    // ---------------------------------------------------------------------

    public function testVehiclesAreListedForTheBranchThatWasAsked(): void
    {
        $this->service->register($this->registerCommand());
        $this->service->register($this->registerCommand(owner: self::OWNER_ELSEWHERE, plate: 'XYZ 9999'));

        $listed = $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));

        $this->assertCount(1, $listed->items);
        $this->assertSame('ABC 1234', $listed->items[0]->plate()->display());
    }

    public function testInactiveVehiclesAreListedToo(): void
    {
        // Hiding them would leave no route to bring one back, and a sold car's
        // history is still the branch's record.
        $id = $this->service->register($this->registerCommand());
        $this->service->deactivate(new DeactivateVehicle($id));

        $listed = $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));

        $this->assertCount(1, $listed->items);
        $this->assertFalse($listed->items[0]->isActive());
    }

    public function testListForCustomerReturnsOnlyThatOwnersVehicles(): void
    {
        $this->service->register($this->registerCommand());
        $this->service->register($this->registerCommand(owner: self::SECOND_OWNER, plate: 'XYZ 9999'));

        $owned = $this->service->listForCustomer(
            BranchId::fromInt(self::BRANCH),
            CustomerId::fromInt(self::SECOND_OWNER),
            Pagination::of(20)
        );

        $this->assertCount(1, $owned->items);
        $this->assertSame('XYZ 9999', $owned->items[0]->plate()->display());
    }

    public function testListForCustomerFollowsATransfer(): void
    {
        $id = $this->service->register($this->registerCommand());

        $this->service->transferOwnership(
            new TransferVehicleOwnership($id, CustomerId::fromInt(self::SECOND_OWNER))
        );

        $formerOwner = $this->service->listForCustomer(
            BranchId::fromInt(self::BRANCH),
            CustomerId::fromInt(self::OWNER),
            Pagination::of(20)
        );

        $this->assertCount(0, $formerOwner->items);
    }

    public function testSearchMatchesOnPlate(): void
    {
        $this->service->register($this->registerCommand());
        $this->service->register($this->registerCommand(owner: self::SECOND_OWNER, plate: 'XYZ 9999'));

        $found = $this->service->search(BranchId::fromInt(self::BRANCH), 'XYZ', Pagination::of(20));

        $this->assertCount(1, $found->items);
        $this->assertSame('XYZ 9999', $found->items[0]->plate()->display());
    }

    public function testSearchMatchesOnMakeAndModel(): void
    {
        $id = $this->service->register($this->registerCommand());
        $this->service->updateDetails(
            new UpdateVehicleDetails($id, VehicleType::Car, make: 'Toyota', model: 'Corolla')
        );
        $this->service->register($this->registerCommand(owner: self::SECOND_OWNER, plate: 'XYZ 9999'));

        $found = $this->service->search(BranchId::fromInt(self::BRANCH), 'corolla', Pagination::of(20));

        $this->assertCount(1, $found->items);
        $this->assertSame('ABC 1234', $found->items[0]->plate()->display());
    }

    public function testSearchIsScopedToItsBranch(): void
    {
        // One branch's search must never surface another branch's vehicles.
        $this->service->register($this->registerCommand(owner: self::OWNER_ELSEWHERE));

        $found = $this->service->search(BranchId::fromInt(self::BRANCH), 'ABC', Pagination::of(20));

        $this->assertCount(0, $found->items);
    }

    public function testGetLoadsASingleVehicle(): void
    {
        $id = $this->service->register($this->registerCommand());

        $this->assertSame('ABC 1234', $this->service->get($id)->plate()->display());
    }

    public function testGetRefusesAnIdentifierThatDoesNotExist(): void
    {
        $this->expectException(VehicleNotFoundException::class);

        $this->service->get(VehicleId::fromInt(404));
    }

    public function testReadingOpensNoTransaction(): void
    {
        // A read is not a write boundary; opening one would be a round trip
        // bought for nothing.
        $this->service->register($this->registerCommand());

        $before = $this->transaction->started;

        $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));
        $this->service->search(BranchId::fromInt(self::BRANCH), 'ABC', Pagination::of(20));
        $this->service->listForCustomer(
            BranchId::fromInt(self::BRANCH),
            CustomerId::fromInt(self::OWNER),
            Pagination::of(20)
        );

        $this->assertSame($before, $this->transaction->started);
    }

    // ---------------------------------------------------------------------
    // Absent by design
    // ---------------------------------------------------------------------

    public function testTheServiceOffersNoDeletionAndNoReorder(): void
    {
        // Removal is deactivate() (ADR-018); vehicles have no display order.
        foreach (['delete', 'remove', 'reorder', 'changeBranch'] as $method) {
            $this->assertFalse(
                method_exists(VehicleService::class, $method),
                sprintf('%s() must not exist on the Vehicle application service.', $method)
            );
        }
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function registerCommand(
        int $owner = self::OWNER,
        string $plate = 'ABC 1234',
        VehicleType $type = VehicleType::Car,
    ): RegisterVehicle {
        return new RegisterVehicle(
            customerId: CustomerId::fromInt($owner),
            plate: PlateNumber::fromString($plate),
            type: $type,
        );
    }

    private function customer(int $id, int $branchId): Customer
    {
        $customer = Customer::create(
            branchId: BranchId::fromInt($branchId),
            name: PersonName::of('Owner', (string) $id),
            phone: PhoneNumber::fromInput('+96650000' . str_pad((string) $id, 4, '0', STR_PAD_LEFT)),
        );
        $customer->assignId(CustomerId::fromInt($id));

        return $customer;
    }
}
