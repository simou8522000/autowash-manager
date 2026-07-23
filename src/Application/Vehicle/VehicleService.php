<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Vehicle;

use AutoWashManager\Application\Vehicle\Command\RegisterVehicle;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Vehicle\Exception\DuplicateActivePlateException;
use AutoWashManager\Domain\Vehicle\Exception\OwnershipTransferException;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleRepositoryInterface;
use AutoWashManager\Domain\Vehicle\VehicleType;

/**
 * Application service for the Vehicle aggregate — the first use case layer in
 * the project, and the pattern Bookings will follow.
 *
 * It owns three responsibilities the aggregate cannot:
 *
 * 1. CROSS-AGGREGATE ORCHESTRATION. Registering a vehicle needs the owning
 *    customer's branch; transferring ownership needs the new owner's branch. The
 *    service loads those from the Customer repository and hands the aggregate the
 *    data it needs, so the aggregate never reaches across to another root.
 *
 * 2. THE DUPLICATE-ACTIVE-PLATE RULE. This is a cross-entity invariant ("no two
 *    active vehicles at a branch share a plate"), so it lives here, not in the
 *    aggregate. It is enforced in the application layer by design (approved) —
 *    NOT by a database UNIQUE constraint — because a hard constraint would
 *    collide with legitimate plate re-use over time.
 *
 * 3. TRANSACTION BOUNDARIES. Every write runs inside transactional(), so the
 *    entity's recorded events are buffered by the deferring dispatcher and
 *    released only after the commit (ADR-010). This is the first real use of the
 *    transaction machinery built in Phase 1.
 *
 * Depends only on Domain contracts and a Core transaction contract — never on
 * Infrastructure or Database directly.
 */
final class VehicleService
{
    public function __construct(
        private readonly VehicleRepositoryInterface $vehicles,
        private readonly CustomerRepositoryInterface $customers,
        private readonly TransactionInterface $transactions,
    ) {
    }

    /**
     * Registers a new vehicle for an existing customer.
     *
     * @throws CustomerNotFoundException When the owner does not exist.
     * @throws DuplicateActivePlateException When an active vehicle already holds the plate.
     */
    public function register(RegisterVehicle $command): VehicleId
    {
        $customer = $this->customers->get($command->customerId);
        $branchId = $customer->branchId();

        if ($this->vehicles->activePlateExists($branchId, $command->plate)) {
            throw DuplicateActivePlateException::forPlate($command->plate);
        }

        $vehicle = Vehicle::register(
            branchId: $branchId,
            customerId: $command->customerId,
            plate: $command->plate,
            type: $command->type,
            vin: $command->vin,
            make: $command->make,
            model: $command->model,
            modelYear: $command->modelYear,
            color: $command->color,
            notes: $command->notes,
        );

        $this->transactions->transactional(function () use ($vehicle): void {
            $this->vehicles->save($vehicle);
        });

        return $vehicle->requireId();
    }

    /**
     * Re-plates a vehicle.
     *
     * The duplicate check applies only when the vehicle is active — an inactive
     * vehicle sharing a plate with an active one is not a conflict, because the
     * rule is about two ACTIVE vehicles.
     *
     * @throws DuplicateActivePlateException
     */
    public function changePlate(VehicleId $id, PlateNumber $plate): void
    {
        $vehicle = $this->vehicles->get($id);

        if ($vehicle->isActive() && $this->vehicles->activePlateExists($vehicle->branchId(), $plate, $id)) {
            throw DuplicateActivePlateException::forPlate($plate);
        }

        $vehicle->changePlate($plate);

        $this->persist($vehicle);
    }

    /**
     * Transfers a vehicle to a new owner within the same branch.
     *
     * @throws CustomerNotFoundException When the new owner does not exist.
     * @throws OwnershipTransferException When the new owner is at a different branch.
     */
    public function transferOwnership(VehicleId $id, CustomerId $newOwner): void
    {
        $vehicle  = $this->vehicles->get($id);
        $customer = $this->customers->get($newOwner);

        // The aggregate asserts the branch matches; the service supplies the data.
        $vehicle->transferOwnership($newOwner, $customer->branchId());

        $this->persist($vehicle);
    }

    public function changeType(VehicleId $id, VehicleType $type): void
    {
        $vehicle = $this->vehicles->get($id);
        $vehicle->changeType($type);

        $this->persist($vehicle);
    }

    public function changeVin(VehicleId $id, ?string $vin): void
    {
        $vehicle = $this->vehicles->get($id);
        $vehicle->changeVin($vin);

        $this->persist($vehicle);
    }

    /**
     * @throws InvalidValueException When the model year is out of range.
     */
    public function updateSpecification(
        VehicleId $id,
        ?string $make,
        ?string $model,
        ?int $modelYear,
        ?string $color,
    ): void {
        $vehicle = $this->vehicles->get($id);
        $vehicle->changeSpecification($make, $model, $modelYear, $color);

        $this->persist($vehicle);
    }

    public function changeNotes(VehicleId $id, ?string $notes): void
    {
        $vehicle = $this->vehicles->get($id);
        $vehicle->changeNotes($notes);

        $this->persist($vehicle);
    }

    /**
     * Reactivating checks the plate rule: a vehicle cannot be brought back to
     * active if another active vehicle has since taken its plate.
     *
     * @throws DuplicateActivePlateException
     */
    public function activate(VehicleId $id): void
    {
        $vehicle = $this->vehicles->get($id);

        if (
            !$vehicle->isActive()
            && $this->vehicles->activePlateExists($vehicle->branchId(), $vehicle->plate(), $id)
        ) {
            throw DuplicateActivePlateException::forPlate($vehicle->plate());
        }

        $vehicle->activate();

        $this->persist($vehicle);
    }

    public function deactivate(VehicleId $id): void
    {
        $vehicle = $this->vehicles->get($id);
        $vehicle->deactivate();

        $this->persist($vehicle);
    }

    /**
     * Saves inside a transaction so recorded events are released post-commit.
     */
    private function persist(Vehicle $vehicle): void
    {
        $this->transactions->transactional(function () use ($vehicle): void {
            $this->vehicles->save($vehicle);
        });
    }
}
