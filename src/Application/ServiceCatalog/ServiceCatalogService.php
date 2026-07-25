<?php

declare(strict_types=1);

namespace AutoWashManager\Application\ServiceCatalog;

use AutoWashManager\Application\ServiceCatalog\Command\ActivateService;
use AutoWashManager\Application\ServiceCatalog\Command\ChangeServicePrice;
use AutoWashManager\Application\ServiceCatalog\Command\ChangeServiceVisibility;
use AutoWashManager\Application\ServiceCatalog\Command\CreateService;
use AutoWashManager\Application\ServiceCatalog\Command\DeactivateService;
use AutoWashManager\Application\ServiceCatalog\Command\ReorderServices;
use AutoWashManager\Application\ServiceCatalog\Command\UpdateServiceDetails;
use AutoWashManager\Application\ServiceCatalog\Exception\ServiceValidationException;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\ServiceCatalog\Exception\ServiceNotFoundException;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\ServiceCatalog\ServiceRepositoryInterface;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Application service for the Service Catalog.
 *
 * ORCHESTRATION ONLY. Every rule the aggregate can enforce with data it already
 * holds stays in the aggregate: name normalisation and emptiness, duration and
 * price bounds, the currency-never-changes rule, idempotent activation. This
 * service adds exactly the rules that need something the aggregate cannot see.
 *
 * 1. THE BRANCH. A service references its branch by id and can never load it, so
 *    this service checks the branch exists, is active, and that the price is in
 *    the branch's currency.
 *
 * 2. NAME UNIQUENESS ACROSS SERVICES. "No two ACTIVE services at a branch share
 *    a name" spans rows, so it lives here — deliberately not a database UNIQUE,
 *    which could not express the active-only qualifier and would block the
 *    legitimate retire-and-recreate cycle. Same shape as the duplicate-plate rule
 *    in VehicleService.
 *
 * 3. TRANSACTION BOUNDARIES. Every write runs inside transactional(), so recorded
 *    events are buffered by the deferring dispatcher and released only after the
 *    commit (ADR-010). The service never dispatches an event itself.
 *
 * NO CLOCK IS INJECTED. Unlike BookingService, no rule here depends on the
 * current time, so the aggregate is left to stamp its own timestamps — the
 * VehicleService pattern.
 *
 * WHY MUTATE-THEN-VERIFY. The uniqueness check needs the NORMALISED name, and
 * normalisation is the aggregate's business. So the change is applied to the
 * in-memory aggregate first and the check runs against the result. When the check
 * fails the exception is thrown before any write, and the mutated instance is
 * discarded unsaved — nothing is persisted and nothing is dispatched.
 *
 * Depends only on Domain contracts and a Core transaction contract; never on
 * Infrastructure or Database.
 */
final class ServiceCatalogService
{
    public function __construct(
        private readonly ServiceRepositoryInterface $services,
        private readonly BranchRepositoryInterface $branches,
        private readonly TransactionInterface $transactions,
    ) {
    }

    /**
     * Adds a service to a branch's catalogue.
     *
     * @throws BranchNotFoundException     When the branch does not exist.
     * @throws ServiceValidationException  When the branch is inactive, the
     *                                     currency is wrong, or the name is taken.
     * @throws InvalidValueException       When the aggregate rejects a field.
     */
    public function create(CreateService $command): ServiceId
    {
        $branch = $this->activeBranch($command->branchId);

        $this->assertPricedInBranchCurrency($command->price->currency->code, $branch);

        // Constructed first so the name is normalised by the aggregate; the
        // uniqueness check then runs against the value that would be stored.
        $service = Service::create(
            branchId: $command->branchId,
            name: $command->name,
            price: $command->price,
            durationMinutes: $command->durationMinutes,
            description: $command->description,
            isPublic: $command->isPublic,
            displayOrder: $command->displayOrder,
        );

        $this->assertNameIsFree($command->branchId, $service->name());

        $this->transactions->transactional(function () use ($service): void {
            $this->services->save($service);
        });

        return $service->requireId();
    }

    /**
     * Corrects a service's name, description and duration.
     *
     * The uniqueness re-check applies only while the service is ACTIVE: a retired
     * service sharing a name with an active one is not a conflict, because the
     * rule is about two active services.
     *
     * @throws ServiceNotFoundException
     * @throws ServiceValidationException When the new name is taken.
     * @throws InvalidValueException      When the aggregate rejects a field.
     */
    public function updateDetails(UpdateServiceDetails $command): void
    {
        $service = $this->services->get($command->serviceId);

        $service->rename($command->name);
        $service->changeDescription($command->description);
        $service->changeDuration($command->durationMinutes);

        if ($service->isActive()) {
            $this->assertNameIsFree($service->branchId(), $service->name(), $command->serviceId);
        }

        $this->persistIfChanged($service);
    }

    /**
     * Reprices a service.
     *
     * No branch lookup is needed: the aggregate refuses a price in any currency
     * but its own, and that currency was validated against the branch when the
     * service was created and can never change. This is the same reasoning that
     * lets BookingService::replaceLines() skip its branch load.
     *
     * @throws ServiceNotFoundException
     * @throws InvalidValueException When the currency differs or the price is negative.
     */
    public function changePrice(ChangeServicePrice $command): void
    {
        $service = $this->services->get($command->serviceId);
        $service->changePrice($command->price);

        $this->persistIfChanged($service);
    }

    /**
     * @throws ServiceNotFoundException
     */
    public function changeVisibility(ChangeServiceVisibility $command): void
    {
        $service = $this->services->get($command->serviceId);
        $service->changeVisibility($command->isPublic);

        $this->persistIfChanged($service);
    }

    /**
     * Returns a retired service to the catalogue.
     *
     * The name rule is re-checked because another service may have taken the name
     * while this one was inactive — the direct analogue of VehicleService's
     * re-plate check on activation.
     *
     * @throws ServiceNotFoundException
     * @throws ServiceValidationException When the name has since been taken.
     */
    public function activate(ActivateService $command): void
    {
        $service = $this->services->get($command->serviceId);

        if (!$service->isActive()) {
            $this->assertNameIsFree($service->branchId(), $service->name(), $command->serviceId);
        }

        $service->activate();

        $this->persistIfChanged($service);
    }

    /**
     * @throws ServiceNotFoundException
     */
    public function deactivate(DeactivateService $command): void
    {
        $service = $this->services->get($command->serviceId);
        $service->deactivate();

        $this->persistIfChanged($service);
    }

    /**
     * Sets the catalogue's display order for a branch.
     *
     * Positional: the service at index 0 becomes display order 0. Every id must
     * belong to the branch, so a reorder can never reach another branch's
     * catalogue, and no id may appear twice.
     *
     * All writes share one transaction, so a partial reorder can never be
     * committed.
     *
     * @throws ServiceValidationException When an id is duplicated or not at the branch.
     */
    public function reorder(ReorderServices $command): void
    {
        if ($command->orderedIds === []) {
            return;
        }

        $this->assertNoDuplicateIds($command->orderedIds);

        $found = $this->services->findManyByIds($command->branchId, $command->orderedIds);

        $byId = [];

        foreach ($found as $service) {
            $byId[$service->requireId()->toInt()] = $service;
        }

        $this->assertAllResolved($command->branchId, $command->orderedIds, $byId);

        $changed = [];

        foreach ($command->orderedIds as $position => $id) {
            $service = $byId[$id->toInt()];
            $service->changeDisplayOrder($position);

            if ($service->hasRecordedEvents()) {
                $changed[] = $service;
            }
        }

        if ($changed === []) {
            return;
        }

        $this->transactions->transactional(function () use ($changed): void {
            foreach ($changed as $service) {
                $this->services->save($service);
            }
        });
    }

    // -----------------------------------------------------------------------
    // Reading
    //
    // Thin, and deliberately present. The admin screens need to list and load
    // services, and a controller holding a repository in order to read would
    // also be able to write with it. One collaborator, one direction — the same
    // reasoning, and the same two methods, as BranchService.
    // -----------------------------------------------------------------------

    /**
     * The full catalogue for a branch, retired services included.
     *
     * Retired services are shown because hiding them would leave no route to
     * reactivate one.
     *
     * @return PaginatedResult<Service>
     */
    public function list(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        return $this->services->findAll($branchId, $pagination);
    }

    /**
     * @throws ServiceNotFoundException
     */
    public function get(ServiceId $id): Service
    {
        return $this->services->get($id);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Saves inside a transaction, but only when the aggregate actually changed.
     *
     * Every mutator on Service is a no-op when given its current value, recording
     * no event and leaving updatedAt alone. Writing in that case would burn a
     * round trip to store a byte-identical row, so the absence of a recorded
     * event is taken as proof there is nothing to persist.
     */
    private function persistIfChanged(Service $service): void
    {
        if (!$service->hasRecordedEvents()) {
            return;
        }

        $this->transactions->transactional(function () use ($service): void {
            $this->services->save($service);
        });
    }

    /**
     * @throws BranchNotFoundException
     * @throws ServiceValidationException
     */
    private function activeBranch(BranchId $branchId): Branch
    {
        $branch = $this->branches->get($branchId);

        if (!$branch->isActive()) {
            throw ServiceValidationException::branchInactive($branchId);
        }

        return $branch;
    }

    /**
     * @throws ServiceValidationException
     */
    private function assertPricedInBranchCurrency(string $priceCurrency, Branch $branch): void
    {
        if ($priceCurrency !== $branch->currency()->code) {
            throw ServiceValidationException::priceCurrencyMismatch($branch->currency()->code, $priceCurrency);
        }
    }

    /**
     * @throws ServiceValidationException
     */
    private function assertNameIsFree(BranchId $branchId, string $name, ?ServiceId $excluding = null): void
    {
        if ($this->services->activeNameExists($branchId, $name, $excluding)) {
            throw ServiceValidationException::duplicateActiveName($branchId, $name);
        }
    }

    /**
     * @param list<ServiceId> $ids
     *
     * @throws ServiceValidationException
     */
    private function assertNoDuplicateIds(array $ids): void
    {
        $seen       = [];
        $duplicates = [];

        foreach ($ids as $id) {
            $value = $id->toInt();

            if (isset($seen[$value])) {
                $duplicates[$value] = true;
            }

            $seen[$value] = true;
        }

        if ($duplicates !== []) {
            throw ServiceValidationException::duplicateServiceIds(array_keys($duplicates));
        }
    }

    /**
     * @param list<ServiceId>      $requested
     * @param array<int, Service>  $resolved
     *
     * @throws ServiceValidationException
     */
    private function assertAllResolved(BranchId $branchId, array $requested, array $resolved): void
    {
        $missing = [];

        foreach ($requested as $id) {
            if (!isset($resolved[$id->toInt()])) {
                $missing[] = $id->toInt();
            }
        }

        if ($missing !== []) {
            throw ServiceValidationException::servicesNotAtBranch($branchId, $missing);
        }
    }
}
