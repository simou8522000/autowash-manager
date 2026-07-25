<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\ServiceCatalog;

use AutoWashManager\Application\ServiceCatalog\Command\ActivateService;
use AutoWashManager\Application\ServiceCatalog\Command\ChangeServicePrice;
use AutoWashManager\Application\ServiceCatalog\Command\ChangeServiceVisibility;
use AutoWashManager\Application\ServiceCatalog\Command\CreateService;
use AutoWashManager\Application\ServiceCatalog\Command\DeactivateService;
use AutoWashManager\Application\ServiceCatalog\Command\ReorderServices;
use AutoWashManager\Application\ServiceCatalog\Command\UpdateServiceDetails;
use AutoWashManager\Application\ServiceCatalog\Exception\ServiceValidationException;
use AutoWashManager\Application\ServiceCatalog\ServiceCatalogService;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceActivated;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceCreated;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceDeactivated;
use AutoWashManager\Domain\ServiceCatalog\Event\ServicePriceChanged;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceUpdated;
use AutoWashManager\Domain\ServiceCatalog\Exception\ServiceNotFoundException;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\Timezone;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeBranchRepository;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use AutoWashManager\Tests\Unit\Application\ServiceCatalog\Support\FakeServiceRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The application service's own responsibilities: the branch rules, name
 * uniqueness across services, reorder integrity, and transaction boundaries.
 *
 * Aggregate-internal rules are NOT re-tested here — they belong to the Domain
 * suite. What is asserted is that the service delegates to the aggregate and
 * neither duplicates nor bypasses it.
 *
 * @covers \AutoWashManager\Application\ServiceCatalog\ServiceCatalogService
 * @covers \AutoWashManager\Application\ServiceCatalog\Exception\ServiceValidationException
 */
final class ServiceCatalogServiceTest extends TestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;

    private ServiceCatalogService $service;
    private FakeServiceRepository $services;
    private FakeBranchRepository $branches;
    private FakeTransaction $transaction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transaction = new FakeTransaction();
        $this->services    = new FakeServiceRepository($this->transaction);
        $this->branches    = new FakeBranchRepository();

        $this->branches->add($this->branch(self::BRANCH));

        $this->service = new ServiceCatalogService(
            $this->services,
            $this->branches,
            $this->transaction,
        );
    }

    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    public function testCreateReturnsTheAssignedIdentifier(): void
    {
        $this->assertSame(1, $this->service->create($this->createCommand())->toInt());
    }

    public function testCreatePersistsAnActiveService(): void
    {
        $id      = $this->service->create($this->createCommand());
        $service = $this->services->get($id);

        $this->assertSame('Exterior Wash', $service->name());
        $this->assertSame(self::BRANCH, $service->branchId()->toInt());
        $this->assertSame(5000, $service->price()->minorUnits);
        $this->assertTrue($service->isActive());
    }

    public function testCreateReleasesTheCreatedEventWithTheAssignedId(): void
    {
        $this->service->create($this->createCommand());

        $this->assertSame([ServiceCreated::class], $this->services->releasedClasses());

        $event = $this->services->released[0];
        $this->assertInstanceOf(ServiceCreated::class, $event);
        $this->assertSame(1, $event->serviceId, 'The id must be backfilled before release.');
    }

    public function testCreateRunsInsideATransaction(): void
    {
        $this->service->create($this->createCommand());

        $this->assertSame(1, $this->transaction->started);
        $this->assertSame(1, $this->transaction->committed);
        $this->assertSame([true], $this->services->activeDuringSave);
    }

    public function testAMissingBranchIsRejected(): void
    {
        $this->expectException(BranchNotFoundException::class);

        $this->service->create($this->createCommand(branchId: 999));
    }

    public function testAnInactiveBranchCannotHaveServices(): void
    {
        $branch = $this->branch(self::BRANCH);
        $branch->deactivate();
        $this->branches->add($branch);

        $this->expectException(ServiceValidationException::class);
        $this->expectExceptionMessage('not active and cannot have catalogue services');

        $this->service->create($this->createCommand());
    }

    public function testAPriceInAnotherCurrencyIsRejected(): void
    {
        $this->expectException(ServiceValidationException::class);
        $this->expectExceptionMessage('must be priced in the branch currency SAR');

        $this->service->create($this->createCommand(currency: 'USD'));
    }

    public function testADuplicateActiveNameIsRejected(): void
    {
        $this->service->create($this->createCommand());

        $this->expectException(ServiceValidationException::class);
        $this->expectExceptionMessage('already exists at branch');

        $this->service->create($this->createCommand());
    }

    public function testTheDuplicateCheckUsesTheNormalisedName(): void
    {
        // The aggregate collapses whitespace, so an untidy duplicate must still
        // be caught — the check runs against what would be stored.
        $this->service->create($this->createCommand());

        $this->expectException(ServiceValidationException::class);

        $this->service->create($this->createCommand(name: '  Exterior   Wash  '));
    }

    public function testAnInactiveServiceDoesNotBlockTheName(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateService($id));

        $newId = $this->service->create($this->createCommand());

        $this->assertNotSame($id->toInt(), $newId->toInt());
    }

    public function testTheSameNameIsFreeAtAnotherBranch(): void
    {
        $this->branches->add($this->branch(self::OTHER_BRANCH));
        $this->service->create($this->createCommand());

        $id = $this->service->create($this->createCommand(branchId: self::OTHER_BRANCH));

        $this->assertSame(self::OTHER_BRANCH, $this->services->get($id)->branchId()->toInt());
    }

    public function testARejectedCreatePersistsNothing(): void
    {
        try {
            $this->service->create($this->createCommand(currency: 'USD'));
        } catch (ServiceValidationException) {
            // expected
        }

        $this->assertSame(0, $this->services->saveCount);
        $this->assertSame(0, $this->transaction->started);
        $this->assertSame([], $this->services->released);
    }

    public function testFieldValidationIsLeftToTheAggregate(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('at least one minute');

        $this->service->create($this->createCommand(duration: 0));
    }

    // ---------------------------------------------------------------------
    // Update details
    // ---------------------------------------------------------------------

    public function testUpdateDetailsAppliesEveryField(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->service->updateDetails(new UpdateServiceDetails(
            serviceId: $id,
            name: 'Premium Wash',
            durationMinutes: 45,
            description: 'Includes wax',
        ));

        $service = $this->services->get($id);

        $this->assertSame('Premium Wash', $service->name());
        $this->assertSame(45, $service->durationMinutes());
        $this->assertSame('Includes wax', $service->description());
    }

    public function testUpdateDetailsCoalescesIntoOneUpdateEvent(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->services->released = [];

        $this->service->updateDetails(new UpdateServiceDetails($id, 'Premium Wash', 45, 'Waxed'));

        $this->assertSame([ServiceUpdated::class], $this->services->releasedClasses());
    }

    public function testRenamingOntoAnActiveNameIsRejected(): void
    {
        $this->service->create($this->createCommand());
        $second = $this->service->create($this->createCommand(name: 'Interior Clean'));

        $this->expectException(ServiceValidationException::class);

        $this->service->updateDetails(new UpdateServiceDetails($second, 'Exterior Wash', 30));
    }

    public function testAServiceMayKeepItsOwnNameWhenUpdating(): void
    {
        // The uniqueness check must exclude the service being edited, or every
        // duration change on an unrenamed service would fail.
        $id = $this->service->create($this->createCommand());

        $this->service->updateDetails(new UpdateServiceDetails($id, 'Exterior Wash', 60));

        $this->assertSame(60, $this->services->get($id)->durationMinutes());
    }

    public function testARetiredServiceMayTakeAnActiveName(): void
    {
        // The rule is about two ACTIVE services; a retired one is not a conflict.
        $this->service->create($this->createCommand());
        $second = $this->service->create($this->createCommand(name: 'Interior Clean'));
        $this->service->deactivate(new DeactivateService($second));

        $this->service->updateDetails(new UpdateServiceDetails($second, 'Exterior Wash', 30));

        $this->assertSame('Exterior Wash', $this->services->get($second)->name());
    }

    public function testUpdatingAnUnknownServiceIsRejected(): void
    {
        $this->expectException(ServiceNotFoundException::class);

        $this->service->updateDetails(new UpdateServiceDetails(ServiceId::fromInt(404), 'X', 30));
    }

    public function testARejectedRenameIsNeverWrittenOrAnnounced(): void
    {
        $this->service->create($this->createCommand());
        $second = $this->service->create($this->createCommand(name: 'Interior Clean'));

        $this->services->saveCount  = 0;
        $this->services->released   = [];
        $this->transaction->started = 0;

        try {
            $this->service->updateDetails(new UpdateServiceDetails($second, 'Exterior Wash', 30));
            self::fail('A duplicate name must be refused.');
        } catch (ServiceValidationException) {
            // expected
        }

        // The guarantee is that nothing was WRITTEN and nothing was ANNOUNCED.
        //
        // Deliberately not asserted: the loaded aggregate's in-memory name. The
        // service applies the change and then verifies it (normalisation is the
        // aggregate's business, so the check needs the normalised value), which
        // leaves the discarded instance carrying the rejected name. A real
        // repository hydrates a fresh aggregate on every get(), so that instance
        // is thrown away unsaved; only this fake, which returns the very object
        // it stored, can observe it at all.
        $this->assertSame(0, $this->services->saveCount, 'A refused rename must not be written.');
        $this->assertSame(0, $this->transaction->started, 'A refused rename must not open a transaction.');
        $this->assertSame([], $this->services->released, 'A refused rename must announce nothing.');
    }

    // ---------------------------------------------------------------------
    // Price
    // ---------------------------------------------------------------------

    public function testChangePriceUpdatesTheServiceAndReleasesItsEvent(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->services->released = [];

        $this->service->changePrice(new ChangeServicePrice($id, $this->money(9000)));

        $this->assertSame(9000, $this->services->get($id)->price()->minorUnits);
        $this->assertSame([ServicePriceChanged::class], $this->services->releasedClasses());
    }

    public function testChangePriceRunsInsideATransaction(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->services->activeDuringSave = [];

        $this->service->changePrice(new ChangeServicePrice($id, $this->money(9000)));

        $this->assertSame([true], $this->services->activeDuringSave);
    }

    public function testTheCurrencyRuleOnRepricingIsLeftToTheAggregate(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('different currencies');

        $this->service->changePrice(new ChangeServicePrice($id, $this->money(9000, 'USD')));
    }

    public function testANegativePriceIsLeftToTheAggregate(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->expectException(InvalidValueException::class);

        $this->service->changePrice(new ChangeServicePrice($id, $this->money(-1)));
    }

    public function testRepricingAnUnknownServiceIsRejected(): void
    {
        $this->expectException(ServiceNotFoundException::class);

        $this->service->changePrice(new ChangeServicePrice(ServiceId::fromInt(404), $this->money(1)));
    }

    // ---------------------------------------------------------------------
    // Visibility
    // ---------------------------------------------------------------------

    public function testChangeVisibilityHidesTheService(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->services->released = [];

        $this->service->changeVisibility(new ChangeServiceVisibility($id, false));

        $this->assertFalse($this->services->get($id)->isPublic());
        $this->assertSame([ServiceUpdated::class], $this->services->releasedClasses());
    }

    public function testHidingDoesNotRetireTheService(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->service->changeVisibility(new ChangeServiceVisibility($id, false));

        $this->assertTrue($this->services->get($id)->isActive());
    }

    // ---------------------------------------------------------------------
    // Activate / deactivate
    // ---------------------------------------------------------------------

    public function testDeactivateRetiresTheService(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->services->released = [];

        $this->service->deactivate(new DeactivateService($id));

        $this->assertFalse($this->services->get($id)->isActive());
        $this->assertSame([ServiceDeactivated::class], $this->services->releasedClasses());
    }

    public function testActivateReturnsTheServiceToTheCatalogue(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateService($id));
        $this->services->released = [];

        $this->service->activate(new ActivateService($id));

        $this->assertTrue($this->services->get($id)->isActive());
        $this->assertSame([ServiceActivated::class], $this->services->releasedClasses());
    }

    public function testReactivationIsRefusedWhenTheNameHasBeenTaken(): void
    {
        $first = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateService($first));

        // A new service claims the freed name while the first is retired.
        $this->service->create($this->createCommand());

        $this->expectException(ServiceValidationException::class);
        $this->expectExceptionMessage('already exists at branch');

        $this->service->activate(new ActivateService($first));
    }

    public function testARefusedReactivationLeavesTheServiceRetired(): void
    {
        $first = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateService($first));
        $this->service->create($this->createCommand());

        try {
            $this->service->activate(new ActivateService($first));
        } catch (ServiceValidationException) {
            // expected
        }

        $this->assertFalse($this->services->get($first)->isActive());
    }

    public function testActivatingAnAlreadyActiveServiceSkipsTheUniquenessCheck(): void
    {
        // Its own name is obviously "taken" by itself; re-checking would fail.
        $id = $this->service->create($this->createCommand());

        $this->service->activate(new ActivateService($id));

        $this->assertTrue($this->services->get($id)->isActive());
    }

    public function testDeactivatingAnUnknownServiceIsRejected(): void
    {
        $this->expectException(ServiceNotFoundException::class);

        $this->service->deactivate(new DeactivateService(ServiceId::fromInt(404)));
    }

    // ---------------------------------------------------------------------
    // No unnecessary saves
    // ---------------------------------------------------------------------

    public function testAnUnchangedUpdateWritesNothing(): void
    {
        $id    = $this->service->create($this->createCommand());
        $saves = $this->services->saveCount;

        $this->service->updateDetails(new UpdateServiceDetails($id, 'Exterior Wash', 30));

        $this->assertSame($saves, $this->services->saveCount);
        $this->assertSame(1, $this->transaction->started, 'No transaction should open for a no-op.');
    }

    public function testRepricingToTheSameAmountWritesNothing(): void
    {
        $id    = $this->service->create($this->createCommand());
        $saves = $this->services->saveCount;

        $this->service->changePrice(new ChangeServicePrice($id, $this->money(5000)));

        $this->assertSame($saves, $this->services->saveCount);
    }

    public function testRedundantVisibilityChangeWritesNothing(): void
    {
        $id    = $this->service->create($this->createCommand());
        $saves = $this->services->saveCount;

        $this->service->changeVisibility(new ChangeServiceVisibility($id, true));

        $this->assertSame($saves, $this->services->saveCount);
    }

    public function testRedundantDeactivationWritesNothing(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateService($id));
        $saves = $this->services->saveCount;

        $this->service->deactivate(new DeactivateService($id));

        $this->assertSame($saves, $this->services->saveCount);
    }

    // ---------------------------------------------------------------------
    // Reorder
    // ---------------------------------------------------------------------

    public function testReorderAssignsPositionalDisplayOrder(): void
    {
        $a = $this->service->create($this->createCommand(name: 'A'));
        $b = $this->service->create($this->createCommand(name: 'B'));
        $c = $this->service->create($this->createCommand(name: 'C'));

        $this->service->reorder(new ReorderServices(BranchId::fromInt(self::BRANCH), [$c, $a, $b]));

        $this->assertSame(0, $this->services->get($c)->displayOrder());
        $this->assertSame(1, $this->services->get($a)->displayOrder());
        $this->assertSame(2, $this->services->get($b)->displayOrder());
    }

    public function testReorderWritesEveryChangedServiceInOneTransaction(): void
    {
        $a = $this->service->create($this->createCommand(name: 'A'));
        $b = $this->service->create($this->createCommand(name: 'B'));
        $this->transaction->started   = 0;
        $this->transaction->committed = 0;
        $this->services->saveCount    = 0;

        $this->service->reorder(new ReorderServices(BranchId::fromInt(self::BRANCH), [$b, $a]));

        $this->assertSame(1, $this->transaction->started, 'All reorder writes share one boundary.');
        $this->assertSame(1, $this->transaction->committed);
        $this->assertSame(1, $this->services->saveCount, 'Only the service whose order moved is written.');
    }

    public function testReorderIsIdempotent(): void
    {
        $a = $this->service->create($this->createCommand(name: 'A'));
        $b = $this->service->create($this->createCommand(name: 'B'));
        $this->service->reorder(new ReorderServices(BranchId::fromInt(self::BRANCH), [$a, $b]));

        $saves = $this->services->saveCount;

        $this->service->reorder(new ReorderServices(BranchId::fromInt(self::BRANCH), [$a, $b]));

        $this->assertSame($saves, $this->services->saveCount, 'A reorder that changes nothing writes nothing.');
    }

    public function testAnEmptyReorderIsANoOp(): void
    {
        $this->service->reorder(new ReorderServices(BranchId::fromInt(self::BRANCH), []));

        $this->assertSame(0, $this->services->saveCount);
        $this->assertSame(0, $this->transaction->started);
    }

    public function testReorderRejectsAnIdFromAnotherBranch(): void
    {
        $this->branches->add($this->branch(self::OTHER_BRANCH));
        $mine     = $this->service->create($this->createCommand(name: 'A'));
        $theirs   = $this->service->create($this->createCommand(branchId: self::OTHER_BRANCH, name: 'B'));

        $this->expectException(ServiceValidationException::class);
        $this->expectExceptionMessage('do not belong to branch');

        $this->service->reorder(new ReorderServices(BranchId::fromInt(self::BRANCH), [$mine, $theirs]));
    }

    public function testReorderRejectsAnUnknownId(): void
    {
        $a = $this->service->create($this->createCommand(name: 'A'));

        $this->expectException(ServiceValidationException::class);

        $this->service->reorder(new ReorderServices(
            BranchId::fromInt(self::BRANCH),
            [$a, ServiceId::fromInt(404)]
        ));
    }

    public function testReorderRejectsDuplicateIds(): void
    {
        $a = $this->service->create($this->createCommand(name: 'A'));

        $this->expectException(ServiceValidationException::class);
        $this->expectExceptionMessage('appeared more than once');

        $this->service->reorder(new ReorderServices(BranchId::fromInt(self::BRANCH), [$a, $a]));
    }

    public function testARejectedReorderPersistsNothing(): void
    {
        $a = $this->service->create($this->createCommand(name: 'A'));
        $this->services->saveCount  = 0;
        $this->transaction->started = 0;

        try {
            $this->service->reorder(new ReorderServices(
                BranchId::fromInt(self::BRANCH),
                [$a, ServiceId::fromInt(404)]
            ));
        } catch (ServiceValidationException) {
            // expected
        }

        $this->assertSame(0, $this->services->saveCount);
        $this->assertSame(0, $this->transaction->started);
    }

    public function testReorderIncludesRetiredServices(): void
    {
        // Display order still matters for the admin list, which shows both.
        $a = $this->service->create($this->createCommand(name: 'A'));
        $b = $this->service->create($this->createCommand(name: 'B'));
        $this->service->deactivate(new DeactivateService($b));

        $this->service->reorder(new ReorderServices(BranchId::fromInt(self::BRANCH), [$b, $a]));

        $this->assertSame(0, $this->services->get($b)->displayOrder());
        $this->assertSame(1, $this->services->get($a)->displayOrder());
    }

    // ---------------------------------------------------------------------
    // Transaction behaviour
    // ---------------------------------------------------------------------

    public function testAFailingWriteRollsBackAndPropagates(): void
    {
        $this->services->failOnSave = new RuntimeException('database is on fire');

        try {
            $this->service->create($this->createCommand());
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
        $this->services->failOnSave = new RuntimeException('nope');

        try {
            $this->service->create($this->createCommand());
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame([], $this->services->released);
    }

    public function testTheServiceItselfDispatchesNothing(): void
    {
        // No dispatcher is injected: every event reaches the outside world
        // through the repository, after the write (ADR-010).
        $this->service->create($this->createCommand());

        $this->assertCount(1, $this->services->released);
        $this->assertSame([true], $this->services->activeDuringSave);
    }

    // ---------------------------------------------------------------------
    // Reading
    //
    // Added with the admin screens: a controller that held a repository in
    // order to read would also be able to write with it.
    // ---------------------------------------------------------------------

    public function testListReturnsTheBranchCatalogueIncludingRetiredServices(): void
    {
        // Retired services are shown because hiding them would leave no route to
        // reactivate one.
        $first = $this->service->create($this->createCommand(name: 'Exterior Wash'));
        $this->service->create($this->createCommand(name: 'Interior Clean'));
        $this->service->deactivate(new DeactivateService($first));

        $this->assertSame(
            2,
            $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::firstPage())->total
        );
    }

    public function testListIsScopedToItsBranch(): void
    {
        $this->branches->add($this->branch(self::OTHER_BRANCH));
        $this->service->create($this->createCommand(name: 'Mine'));
        $this->service->create($this->createCommand(branchId: self::OTHER_BRANCH, name: 'Theirs'));

        $page = $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(1, $page->total);
        $this->assertSame('Mine', $page->items[0]->name());
    }

    public function testGetReturnsTheAggregate(): void
    {
        $id = $this->service->create($this->createCommand(name: 'Exterior Wash'));

        $this->assertSame('Exterior Wash', $this->service->get($id)->name());
    }

    public function testGettingAnUnknownServiceIsRejected(): void
    {
        $this->expectException(ServiceNotFoundException::class);

        $this->service->get(ServiceId::fromInt(404));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function money(int $minorUnits, string $currency = 'SAR'): Money
    {
        return Money::fromMinorUnits($minorUnits, Currency::fromCode($currency));
    }

    private function createCommand(
        int $branchId = self::BRANCH,
        string $name = 'Exterior Wash',
        int $minorUnits = 5000,
        int $duration = 30,
        string $currency = 'SAR',
    ): CreateService {
        return new CreateService(
            branchId: BranchId::fromInt($branchId),
            name: $name,
            price: $this->money($minorUnits, $currency),
            durationMinutes: $duration,
        );
    }

    private function branch(int $id): Branch
    {
        $branch = Branch::create(
            slug: Slug::fromString('branch-' . $id),
            name: 'Branch ' . $id,
            timezone: Timezone::fromString('Asia/Riyadh'),
            currency: Currency::fromCode('SAR'),
        );
        $branch->assignId(BranchId::fromInt($id));

        return $branch;
    }
}
