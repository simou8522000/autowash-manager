<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Vehicle;

use AutoWashManager\Application\Vehicle\Command\ActivateVehicle;
use AutoWashManager\Application\Vehicle\Command\ChangeVehiclePlate;
use AutoWashManager\Application\Vehicle\Command\DeactivateVehicle;
use AutoWashManager\Application\Vehicle\Command\RegisterVehicle;
use AutoWashManager\Application\Vehicle\Command\TransferVehicleOwnership;
use AutoWashManager\Application\Vehicle\Command\UpdateVehicleDetails;
use AutoWashManager\Application\Vehicle\Exception\VehicleValidationException;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Vehicle\Exception\OwnershipTransferException;
use AutoWashManager\Domain\Vehicle\Exception\VehicleNotFoundException;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleRepositoryInterface;
use AutoWashManager\Domain\Vehicle\VehicleType;

/**
 * Application service for the Vehicle aggregate.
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
 *    NOT by a database UNIQUE constraint — because a hard constraint could not
 *    express the active-only qualifier and would block legitimate plate re-use.
 *    That is the same reasoning ServiceCatalogService and WashBayService apply to
 *    their names, and the deliberate opposite of Customer, whose per-branch phone
 *    rule is unconditional and therefore IS a database constraint.
 *
 * 3. TRANSACTION BOUNDARIES. Every write runs inside transactional(), so the
 *    entity's recorded events are buffered by the deferring dispatcher and
 *    released only after the commit (ADR-010).
 *
 * TWO LEVELS OF WRITE API, ON PURPOSE. The command-taking methods — register,
 * updateDetails, changePlate, transferOwnership, activate, deactivate — are the
 * surface a caller should use: they express one operator intent each, and they
 * are what Presentation builds. Beneath them, changeType(), changeVin(),
 * updateSpecification() and changeNotes() remain as single-field mutators.
 * updateDetails() is not a parallel implementation of those four; it delegates to
 * the same aggregate calls in one transaction, so the two can never disagree.
 *
 * NO CLOCK IS INJECTED. No rule here depends on the current time, so the
 * aggregate stamps its own timestamps.
 *
 * NOTABLY ABSENT: any reorder — vehicles have no display order on the aggregate
 * or in the table; and any delete — removal is deactivate() (ADR-018), which is
 * also what releases the plate for re-use.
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
     * @throws VehicleValidationException When an active vehicle already holds the plate.
     */
    public function register(RegisterVehicle $command): VehicleId
    {
        $customer = $this->customers->get($command->customerId);
        $branchId = $customer->branchId();

        if ($this->vehicles->activePlateExists($branchId, $command->plate)) {
            throw VehicleValidationException::duplicateActivePlate($command->plate);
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
     * Corrects a vehicle's type, VIN, specification and notes in one write.
     *
     * The four aggregate mutators are called in turn and the result saved once,
     * because the aggregate coalesces consecutive field changes into a single
     * VehicleUpdated event. Calling the four single-field service methods instead
     * would produce four transactions and four events for what an operator did as
     * one save.
     *
     * No branch lookup and no plate check: none of these fields is a lookup key,
     * and the branch cannot change.
     *
     * @throws VehicleNotFoundException
     * @throws InvalidValueException When the aggregate rejects a field.
     */
    public function updateDetails(UpdateVehicleDetails $command): void
    {
        $vehicle = $this->vehicles->get($command->vehicleId);

        $vehicle->changeType($command->type);
        $vehicle->changeVin($command->vin);
        $vehicle->changeSpecification(
            $command->make,
            $command->model,
            $command->modelYear,
            $command->color,
        );
        $vehicle->changeNotes($command->notes);

        $this->persistIfChanged($vehicle);
    }

    /**
     * Re-plates a vehicle.
     *
     * The duplicate check applies only when the vehicle is active — an inactive
     * vehicle sharing a plate with an active one is not a conflict, because the
     * rule is about two ACTIVE vehicles.
     *
     * @throws VehicleNotFoundException
     * @throws VehicleValidationException
     */
    public function changePlate(ChangeVehiclePlate $command): void
    {
        $vehicle = $this->vehicles->get($command->vehicleId);

        if (
            $vehicle->isActive()
            && $this->vehicles->activePlateExists($vehicle->branchId(), $command->plate, $command->vehicleId)
        ) {
            throw VehicleValidationException::duplicateActivePlate($command->plate);
        }

        $vehicle->changePlate($command->plate);

        $this->persistIfChanged($vehicle);
    }

    /**
     * Transfers a vehicle to a new owner within the same branch.
     *
     * The new owner's branch is read from the loaded customer, never from the
     * caller, so a request cannot assert the very thing being verified.
     *
     * @throws VehicleNotFoundException
     * @throws CustomerNotFoundException  When the new owner does not exist.
     * @throws OwnershipTransferException When the new owner is at a different branch.
     */
    public function transferOwnership(TransferVehicleOwnership $command): void
    {
        $vehicle  = $this->vehicles->get($command->vehicleId);
        $customer = $this->customers->get($command->newOwnerId);

        // The aggregate asserts the branch matches; the service supplies the data.
        $vehicle->transferOwnership($command->newOwnerId, $customer->branchId());

        $this->persistIfChanged($vehicle);
    }

    /**
     * Returns a vehicle to the branch's active roster.
     *
     * The plate rule is re-checked because a deactivated vehicle releases its
     * plate, so another car may have taken it meanwhile — the direct analogue of
     * ServiceCatalogService::activate().
     *
     * @throws VehicleNotFoundException
     * @throws VehicleValidationException When the plate has since been taken.
     */
    public function activate(ActivateVehicle $command): void
    {
        $vehicle = $this->vehicles->get($command->vehicleId);

        if (
            !$vehicle->isActive()
            && $this->vehicles->activePlateExists(
                $vehicle->branchId(),
                $vehicle->plate(),
                $command->vehicleId
            )
        ) {
            throw VehicleValidationException::duplicateActivePlate($vehicle->plate());
        }

        $vehicle->activate();

        $this->persistIfChanged($vehicle);
    }

    /**
     * Takes a vehicle off the branch's active roster, releasing its plate.
     *
     * @throws VehicleNotFoundException
     */
    public function deactivate(DeactivateVehicle $command): void
    {
        $vehicle = $this->vehicles->get($command->vehicleId);
        $vehicle->deactivate();

        $this->persistIfChanged($vehicle);
    }

    // -----------------------------------------------------------------------
    // Single-field mutators
    //
    // Retained beneath the command API. Each is the narrowest possible write and
    // none duplicates a rule: updateDetails() calls the same aggregate methods,
    // so the two paths cannot diverge in behaviour, only in how many writes they
    // cost.
    // -----------------------------------------------------------------------

    /**
     * @throws VehicleNotFoundException
     */
    public function changeType(VehicleId $id, VehicleType $type): void
    {
        $vehicle = $this->vehicles->get($id);
        $vehicle->changeType($type);

        $this->persistIfChanged($vehicle);
    }

    /**
     * @throws VehicleNotFoundException
     */
    public function changeVin(VehicleId $id, ?string $vin): void
    {
        $vehicle = $this->vehicles->get($id);
        $vehicle->changeVin($vin);

        $this->persistIfChanged($vehicle);
    }

    /**
     * @throws VehicleNotFoundException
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

        $this->persistIfChanged($vehicle);
    }

    /**
     * @throws VehicleNotFoundException
     */
    public function changeNotes(VehicleId $id, ?string $notes): void
    {
        $vehicle = $this->vehicles->get($id);
        $vehicle->changeNotes($notes);

        $this->persistIfChanged($vehicle);
    }

    // -----------------------------------------------------------------------
    // Reading
    //
    // Thin, and deliberately present. The admin screens need to list, search and
    // load vehicles, and a controller holding a repository in order to read would
    // also be able to write with it. One collaborator, one direction — the same
    // reasoning as every other application service in the project.
    //
    // FOUR METHODS RATHER THAN THREE, because a vehicle has a second scope axis
    // no other module has: it belongs to a customer as well as a branch, and
    // "show me this customer's cars" is a question a screen genuinely asks.
    // findActive(), findByPlate() and the count queries stay unexposed: no caller
    // asks them, and an API without a caller is a guess about the future.
    // -----------------------------------------------------------------------

    /**
     * Every vehicle at a branch, inactive ones included.
     *
     * Inactive vehicles are shown because hiding them would leave no route to
     * bring one back, and because a sold car's history is still the branch's
     * record.
     *
     * @return PaginatedResult<Vehicle>
     */
    public function list(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        return $this->vehicles->findAll($branchId, $pagination);
    }

    /**
     * Free-text search over plate, make and model, within one branch.
     *
     * Scoped like every other collection query, so one branch's search can never
     * surface another branch's vehicles.
     *
     * @return PaginatedResult<Vehicle>
     */
    public function search(BranchId $branchId, string $term, Pagination $pagination): PaginatedResult
    {
        return $this->vehicles->search($branchId, $term, $pagination);
    }

    /**
     * One customer's vehicles.
     *
     * The branch is taken as well as the customer, because the repository scopes
     * every collection query by branch and this is no exception — the branch is
     * the owning customer's own.
     *
     * @return PaginatedResult<Vehicle>
     */
    public function listForCustomer(
        BranchId $branchId,
        CustomerId $customerId,
        Pagination $pagination
    ): PaginatedResult {
        return $this->vehicles->findForCustomer($branchId, $customerId, $pagination);
    }

    /**
     * @throws VehicleNotFoundException
     */
    public function get(VehicleId $id): Vehicle
    {
        return $this->vehicles->get($id);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Saves inside a transaction, but only when the aggregate actually changed.
     *
     * Every mutator on Vehicle is a no-op when given its current value, recording
     * no event and leaving updatedAt alone. Writing in that case would burn a
     * round trip to store a byte-identical row, so the absence of a recorded
     * event is taken as proof there is nothing to persist. Same approach as
     * ServiceCatalogService, StaffService, WashBayService and CustomerService.
     */
    private function persistIfChanged(Vehicle $vehicle): void
    {
        if (!$vehicle->hasRecordedEvents()) {
            return;
        }

        $this->transactions->transactional(function () use ($vehicle): void {
            $this->vehicles->save($vehicle);
        });
    }
}
