<?php

declare(strict_types=1);

namespace AutoWashManager\Application\ServiceCatalog;

use AutoWashManager\Application\ServiceCatalog\Exception\BookingLineAssemblyException;
use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\ServiceCatalog\ServiceRepositoryInterface;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * Turns chosen catalogue services into immutable BookingLine snapshots.
 *
 * THIS IS THE SEAM BETWEEN TWO MODULES, AND IT IS THE ONLY ONE. Booking and
 * Service Catalog never reference each other's aggregates: a BookingLine holds a
 * plain integer `serviceId` and copies of the name, price and duration, while a
 * Service knows nothing about bookings at all. Composition happens here, in the
 * Application layer, where loading one aggregate to build another is legitimate.
 *
 * The alternative — letting Booking hold a Service, or letting the aggregate
 * reach for a repository — would couple two lifecycles that must stay
 * independent, and would make a booking's historical price depend on a row that
 * is still being edited.
 *
 * WHY SNAPSHOTS, RESTATED. Once a line is built the connection to the catalogue
 * is severed. Repricing a service, renaming it, changing its duration or retiring
 * it entirely has no effect on any booking already taken — the customer is
 * charged what they agreed to. Only NEW assemblies see the new values. The soft
 * `serviceId` survives alongside the snapshot so reporting can still group by
 * service across a rename.
 *
 * WHAT IT VALIDATES, AND WHAT IT DELIBERATELY DOES NOT.
 *
 *   Validated here (cross-aggregate — nothing else can):
 *     - every requested service exists AT THIS BRANCH
 *     - every requested service is still bookable (retired ones are refused)
 *     - no service is requested twice
 *
 *   Left to the Domain, on purpose:
 *     - quantity of at least one, and the field rules  → BookingLine
 *     - at least one line on a booking                 → Booking
 *     - all lines sharing one currency                 → Booking
 *
 * The currency rule is worth spelling out: every service at a branch is priced in
 * that branch's currency (ServiceCatalogService enforces it on create, and a
 * service's currency can never change), and this query is branch-scoped, so a
 * mixed-currency result is structurally impossible. Re-checking it here would
 * duplicate an invariant Booking already owns.
 *
 * ORDER IS THE CALLER'S. The repository makes no promise about the order it
 * returns rows in, so results are keyed by id and the REQUESTED sequence is
 * replayed. That order becomes the line position persisted on the booking, so
 * getting it wrong would silently reorder an operator's chosen line-up.
 *
 * ONE QUERY. Every service is resolved in a single findManyByIds() call, because
 * this runs on the booking-creation path and a per-line lookup would be an N+1 on
 * the hottest write in the product.
 */
final class BookingLineAssembler
{
    public function __construct(
        private readonly ServiceRepositoryInterface $services,
    ) {
    }

    /**
     * Builds the line snapshots for a booking at a branch.
     *
     * Returns an empty list for an empty request; the "at least one line" rule
     * belongs to Booking, which will reject it.
     *
     * @param list<RequestedService> $requested
     *
     * @return list<BookingLine>
     *
     * @throws BookingLineAssemblyException When a service is unknown at the
     *                                      branch, retired, or requested twice.
     * @throws InvalidValueException        When BookingLine rejects a field.
     */
    public function assemble(BranchId $branchId, array $requested): array
    {
        if ($requested === []) {
            return [];
        }

        $this->assertNoDuplicates($requested);

        $ids = [];

        foreach ($requested as $request) {
            $ids[] = $request->serviceId;
        }

        $byId = $this->resolve($branchId, $ids);

        $lines = [];

        foreach ($requested as $request) {
            $service = $byId[$request->serviceId->toInt()];

            if (!$service->isActive()) {
                throw BookingLineAssemblyException::serviceNotBookable(
                    $service->requireId()->toInt(),
                    $service->name()
                );
            }

            // The snapshot. Every value is read now and frozen into the line;
            // the Service object is not retained beyond this loop.
            $lines[] = BookingLine::create(
                serviceId: $service->requireId()->toInt(),
                name: $service->name(),
                unitPrice: $service->price(),
                durationMinutes: $service->durationMinutes(),
                quantity: $request->quantity,
            );
        }

        return $lines;
    }

    /**
     * Loads every requested service in one query, keyed by id.
     *
     * The query is branch-scoped, so a service belonging to another branch simply
     * does not come back and is reported as unknown — a caller can never discover
     * another branch's catalogue by probing ids.
     *
     * @param list<ServiceId> $ids
     *
     * @return array<int, Service>
     *
     * @throws BookingLineAssemblyException
     */
    private function resolve(BranchId $branchId, array $ids): array
    {
        $byId = [];

        foreach ($this->services->findManyByIds($branchId, $ids) as $service) {
            $byId[$service->requireId()->toInt()] = $service;
        }

        $missing = [];

        foreach ($ids as $id) {
            if (!isset($byId[$id->toInt()])) {
                $missing[] = $id->toInt();
            }
        }

        if ($missing !== []) {
            throw BookingLineAssemblyException::unknownServices($branchId, $missing);
        }

        return $byId;
    }

    /**
     * @param list<RequestedService> $requested
     *
     * @throws BookingLineAssemblyException
     */
    private function assertNoDuplicates(array $requested): void
    {
        $seen       = [];
        $duplicates = [];

        foreach ($requested as $request) {
            $value = $request->serviceId->toInt();

            if (isset($seen[$value])) {
                $duplicates[$value] = true;
            }

            $seen[$value] = true;
        }

        if ($duplicates !== []) {
            throw BookingLineAssemblyException::duplicateServices(array_keys($duplicates));
        }
    }
}
