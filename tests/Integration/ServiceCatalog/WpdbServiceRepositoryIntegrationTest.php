<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\ServiceCatalog;

use AutoWashManager\Core\Event\DeferringEventDispatcher;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceCreated;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceDeactivated;
use AutoWashManager\Domain\ServiceCatalog\Event\ServicePriceChanged;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceUpdated;
use AutoWashManager\Domain\ServiceCatalog\Exception\ServiceNotFoundException;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Infrastructure\Persistence\ServiceCatalog\ServiceMapper;
use AutoWashManager\Infrastructure\Persistence\ServiceCatalog\WpdbServiceRepository;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Integration tests for the catalogue repository over real SQL.
 *
 * Mirrors the Vehicle repository suite: real mapper, real repository, real
 * dispatcher, real SQLite. Proves the branch scoping, the active-only filters
 * and the deterministic ordering that the in-memory fakes cannot.
 *
 * @covers \AutoWashManager\Infrastructure\Persistence\ServiceCatalog\WpdbServiceRepository
 * @covers \AutoWashManager\Infrastructure\Persistence\ServiceCatalog\ServiceMapper
 */
final class WpdbServiceRepositoryIntegrationTest extends IntegrationTestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;

    private WpdbServiceRepository $repository;
    private RecordingDispatcher $dispatched;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dispatched = new RecordingDispatcher();

        $this->repository = new WpdbServiceRepository(
            $this->wpdb,
            new NullLogger(),
            new ServiceMapper(),
            new DeferringEventDispatcher($this->dispatched),
        );
    }

    // ---------------------------------------------------------------------
    // Save and reload
    // ---------------------------------------------------------------------

    public function testSavingANewServiceAssignsAnIdentifier(): void
    {
        $service = $this->newService();

        $this->repository->save($service);

        $this->assertTrue($service->isPersisted());
        $this->assertGreaterThan(0, $service->requireId()->toInt());
    }

    public function testEveryFieldSurvivesARoundTrip(): void
    {
        $service = $this->newService(
            name: 'Premium Wash',
            minorUnits: 12500,
            duration: 45,
            description: 'Includes wax',
            isPublic: false,
            displayOrder: 3,
        );
        $this->repository->save($service);

        $loaded = $this->repository->get($service->requireId());

        $this->assertSame(self::BRANCH, $loaded->branchId()->toInt());
        $this->assertSame('Premium Wash', $loaded->name());
        $this->assertSame('Includes wax', $loaded->description());
        $this->assertSame(12500, $loaded->price()->minorUnits);
        $this->assertSame(45, $loaded->durationMinutes());
        $this->assertFalse($loaded->isPublic());
        $this->assertSame(3, $loaded->displayOrder());
        $this->assertTrue($loaded->isActive());
    }

    public function testANullDescriptionRoundTrips(): void
    {
        $service = $this->newService();
        $this->repository->save($service);

        $this->assertNull($this->repository->get($service->requireId())->description());
    }

    public function testAPublicFlagRoundTripsWhenTrue(): void
    {
        $service = $this->newService(isPublic: true);
        $this->repository->save($service);

        $this->assertTrue($this->repository->get($service->requireId())->isPublic());
    }

    public function testMoneyRoundTripsWithItsCurrency(): void
    {
        $service = $this->newService(minorUnits: 9999, currency: 'SAR');
        $this->repository->save($service);

        $price = $this->repository->get($service->requireId())->price();

        $this->assertSame(9999, $price->minorUnits);
        $this->assertSame('SAR', $price->currency->code);
        $this->assertSame('99.99', $price->toDecimalString());
    }

    public function testAZeroDecimalCurrencyIsNotMisread(): void
    {
        // 1000 JPY is 1000 minor units. Reading it with a two-decimal assumption
        // would report 10.00 — the classic factor-of-100 error.
        $service = $this->newService(minorUnits: 1000, currency: 'JPY');
        $this->repository->save($service);

        $price = $this->repository->get($service->requireId())->price();

        $this->assertSame('1000', $price->toDecimalString());
        $this->assertSame('JPY', $price->currency->code);
    }

    public function testAFreeServiceRoundTrips(): void
    {
        $service = $this->newService(minorUnits: 0);
        $this->repository->save($service);

        $this->assertSame(0, $this->repository->get($service->requireId())->price()->minorUnits);
    }

    public function testTimestampsRoundTripInUtc(): void
    {
        $now     = new DateTimeImmutable('2026-07-24 06:15:00', new DateTimeZone('UTC'));
        $service = $this->newService(now: $now);
        $this->repository->save($service);

        $loaded = $this->repository->get($service->requireId());

        $this->assertSame($now->getTimestamp(), $loaded->createdAt()->getTimestamp());
        $this->assertSame($now->getTimestamp(), $loaded->updatedAt()->getTimestamp());
        $this->assertSame('UTC', $loaded->createdAt()->getTimezone()->getName());
    }

    // ---------------------------------------------------------------------
    // Update
    // ---------------------------------------------------------------------

    public function testARenameIsPersisted(): void
    {
        $service = $this->newService();
        $this->repository->save($service);

        $service->rename('Deluxe Wash');
        $this->repository->save($service);

        $this->assertSame('Deluxe Wash', $this->repository->get($service->requireId())->name());
    }

    public function testAPriceChangeIsPersisted(): void
    {
        $service = $this->newService();
        $this->repository->save($service);

        $service->changePrice(Money::fromMinorUnits(7500, Currency::fromCode('SAR')));
        $this->repository->save($service);

        $this->assertSame(7500, $this->repository->get($service->requireId())->price()->minorUnits);
    }

    public function testRetirementIsPersisted(): void
    {
        $service = $this->newService();
        $this->repository->save($service);

        $service->deactivate();
        $this->repository->save($service);

        $this->assertFalse($this->repository->get($service->requireId())->isActive());
    }

    public function testUpdatingDoesNotCreateASecondRow(): void
    {
        $service = $this->newService();
        $this->repository->save($service);
        $service->rename('Deluxe Wash');
        $this->repository->save($service);

        $this->assertSame(1, $this->repository->countAll(BranchId::fromInt(self::BRANCH)));
    }

    public function testUpdatedAtAdvancesButCreatedAtDoesNot(): void
    {
        $created = new DateTimeImmutable('2026-07-01 08:00:00', new DateTimeZone('UTC'));
        $service = $this->newService(now: $created);
        $this->repository->save($service);

        $service->rename('Deluxe Wash', new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC')));
        $this->repository->save($service);

        $loaded = $this->repository->get($service->requireId());

        $this->assertSame($created->getTimestamp(), $loaded->createdAt()->getTimestamp());
        $this->assertGreaterThan($created->getTimestamp(), $loaded->updatedAt()->getTimestamp());
    }

    // ---------------------------------------------------------------------
    // Not found
    // ---------------------------------------------------------------------

    public function testFindReturnsNullForAnUnknownId(): void
    {
        $this->assertNull($this->repository->find(ServiceId::fromInt(999)));
    }

    public function testGetThrowsForAnUnknownId(): void
    {
        $this->expectException(ServiceNotFoundException::class);

        $this->repository->get(ServiceId::fromInt(999));
    }

    public function testALookupByIdIsUnscoped(): void
    {
        // The surrogate id is globally unique, so it cannot leak a list;
        // authorising the branch is an application concern.
        $service = $this->newService(branchId: self::OTHER_BRANCH);
        $this->repository->save($service);

        $this->assertNotNull($this->repository->find($service->requireId()));
    }

    // ---------------------------------------------------------------------
    // findManyByIds
    // ---------------------------------------------------------------------

    public function testFindManyByIdsReturnsTheRequestedServices(): void
    {
        $a = $this->saved('A');
        $b = $this->saved('B');
        $this->saved('C');

        $found = $this->repository->findManyByIds(BranchId::fromInt(self::BRANCH), [$a, $b]);

        $this->assertCount(2, $found);
        $this->assertSame(['A', 'B'], $this->names($found));
    }

    public function testFindManyByIdsIsBranchScoped(): void
    {
        $mine   = $this->saved('A');
        $theirs = $this->saved('B', branchId: self::OTHER_BRANCH);

        $found = $this->repository->findManyByIds(BranchId::fromInt(self::BRANCH), [$mine, $theirs]);

        $this->assertCount(1, $found);
        $this->assertSame('A', $found[0]->name());
    }

    public function testFindManyByIdsReturnsNothingForAnEmptyList(): void
    {
        $this->saved('A');

        $this->assertSame([], $this->repository->findManyByIds(BranchId::fromInt(self::BRANCH), []));
    }

    public function testFindManyByIdsSilentlyOmitsUnknownIds(): void
    {
        $a = $this->saved('A');

        $found = $this->repository->findManyByIds(
            BranchId::fromInt(self::BRANCH),
            [$a, ServiceId::fromInt(404)]
        );

        $this->assertCount(1, $found);
    }

    public function testFindManyByIdsIncludesRetiredServices(): void
    {
        // The caller decides what a retired service means; the query does not
        // pre-judge it.
        $a       = $this->saved('A');
        $service = $this->repository->get($a);
        $service->deactivate();
        $this->repository->save($service);

        $found = $this->repository->findManyByIds(BranchId::fromInt(self::BRANCH), [$a]);

        $this->assertCount(1, $found);
        $this->assertFalse($found[0]->isActive());
    }

    public function testFindManyByIdsToleratesDuplicateIds(): void
    {
        $a = $this->saved('A');

        $found = $this->repository->findManyByIds(BranchId::fromInt(self::BRANCH), [$a, $a]);

        $this->assertCount(1, $found, 'A duplicated id must not duplicate the row.');
    }

    public function testFindManyByIdsHydratesFullState(): void
    {
        $a = $this->saved('A', minorUnits: 4321, duration: 55);

        $found = $this->repository->findManyByIds(BranchId::fromInt(self::BRANCH), [$a]);

        $this->assertSame(4321, $found[0]->price()->minorUnits);
        $this->assertSame(55, $found[0]->durationMinutes());
    }

    // ---------------------------------------------------------------------
    // activeNameExists
    // ---------------------------------------------------------------------

    public function testActiveNameExistsFindsAnActiveService(): void
    {
        $this->saved('Exterior Wash');

        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'Exterior Wash')
        );
    }

    public function testActiveNameExistsIsFalseForAnUnusedName(): void
    {
        $this->saved('Exterior Wash');

        $this->assertFalse(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'Interior Clean')
        );
    }

    public function testARetiredServiceDoesNotHoldItsName(): void
    {
        // This is what makes retire-and-recreate work, and why there is no
        // database UNIQUE on the name.
        $id      = $this->saved('Exterior Wash');
        $service = $this->repository->get($id);
        $service->deactivate();
        $this->repository->save($service);

        $this->assertFalse(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'Exterior Wash')
        );
    }

    public function testActiveNameExistsIsBranchScoped(): void
    {
        $this->saved('Exterior Wash', branchId: self::OTHER_BRANCH);

        $this->assertFalse(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'Exterior Wash')
        );
        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::OTHER_BRANCH), 'Exterior Wash')
        );
    }

    public function testActiveNameExistsCanExcludeTheServiceItself(): void
    {
        $id = $this->saved('Exterior Wash');

        $this->assertFalse(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'Exterior Wash', $id),
            'A service must not collide with itself when it keeps its own name.'
        );
    }

    public function testExcludingOneServiceStillFindsAnother(): void
    {
        $first = $this->saved('Exterior Wash');
        $this->saved('Interior Clean');

        // Renaming "Interior Clean" onto the first service's name must still
        // collide, even though the check excludes the service being renamed.
        $second = $this->saved('Spare');

        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'Exterior Wash', $second),
            'Excluding an unrelated service must not hide the real conflict.'
        );
        $this->assertNotSame($first->toInt(), $second->toInt());
    }

    public function testTheDuplicateCheckIsCaseInsensitive(): void
    {
        // The defect TD-3 fixes, over real SQL. Before the canonical column this
        // returned false on SQLite and true on MySQL under a _ci collation — the
        // suite asserted semantics the product did not ship.
        $this->saved('Exterior Wash');

        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'EXTERIOR WASH')
        );
        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'exterior wash')
        );
    }

    public function testTheDuplicateCheckIgnoresSurroundingAndRepeatedWhitespace(): void
    {
        $this->saved('Exterior Wash');

        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), '  Exterior   Wash ')
        );
    }

    public function testACaseVariantIsStillFreeOnceTheServiceIsRetired(): void
    {
        // Canonicalising must not break the retire-and-recreate cycle.
        $id  = $this->saved('Exterior Wash');
        $service = $this->repository->get($id);
        $service->deactivate();
        $this->repository->save($service);

        $this->assertFalse(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'EXTERIOR WASH')
        );
    }

    public function testARenameKeepsTheStoredComparableFormInStep(): void
    {
        // The column is written on every save, so a rename must move the match
        // with it — an update that wrote only `name` would leave the old label
        // still blocking new services.
        $id  = $this->saved('Exterior Wash');
        $service = $this->repository->get($id);
        $service->rename('Interior Clean');
        $this->repository->save($service);

        $this->assertFalse(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'exterior wash')
        );
        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'INTERIOR CLEAN')
        );
    }

    // ---------------------------------------------------------------------
    // Collections, ordering and pagination
    // ---------------------------------------------------------------------

    public function testFindAllIncludesRetiredServices(): void
    {
        $this->saved('A');
        $id      = $this->saved('B');
        $service = $this->repository->get($id);
        $service->deactivate();
        $this->repository->save($service);

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(2, $page->total);
    }

    public function testFindAllIsBranchScoped(): void
    {
        $this->saved('A');
        $this->saved('B', branchId: self::OTHER_BRANCH);

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(1, $page->total);
    }

    public function testFindActiveExcludesRetiredServices(): void
    {
        $this->saved('A');
        $id      = $this->saved('B');
        $service = $this->repository->get($id);
        $service->deactivate();
        $this->repository->save($service);

        $page = $this->repository->findActive(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(1, $page->total);
        $this->assertSame('A', $page->items[0]->name());
    }

    public function testFindActiveIsBranchScoped(): void
    {
        $this->saved('A');
        $this->saved('B', branchId: self::OTHER_BRANCH);

        $page = $this->repository->findActive(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(1, $page->total);
    }

    public function testResultsAreOrderedByDisplayOrder(): void
    {
        $this->saved('Third', displayOrder: 2);
        $this->saved('First', displayOrder: 0);
        $this->saved('Second', displayOrder: 1);

        $page = $this->repository->findActive(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(['First', 'Second', 'Third'], $this->names($page->items));
    }

    public function testEqualDisplayOrdersBreakTiesByName(): void
    {
        // Without a deterministic tiebreak a page of equally-ordered services
        // would shuffle between requests and pagination would drop rows.
        $this->saved('Charlie', displayOrder: 0);
        $this->saved('Alpha', displayOrder: 0);
        $this->saved('Bravo', displayOrder: 0);

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(['Alpha', 'Bravo', 'Charlie'], $this->names($page->items));
    }

    public function testPaginationLimitsThePageButReportsTheTotal(): void
    {
        $this->saved('A', displayOrder: 0);
        $this->saved('B', displayOrder: 1);
        $this->saved('C', displayOrder: 2);

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::of(2, 1));

        $this->assertCount(2, $page->items);
        $this->assertSame(3, $page->total);
        $this->assertTrue($page->hasMore());
        $this->assertSame(['A', 'B'], $this->names($page->items));
    }

    public function testTheSecondPageContinuesTheOrdering(): void
    {
        $this->saved('A', displayOrder: 0);
        $this->saved('B', displayOrder: 1);
        $this->saved('C', displayOrder: 2);

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::of(2, 2));

        $this->assertSame(['C'], $this->names($page->items));
        $this->assertFalse($page->hasMore());
    }

    // ---------------------------------------------------------------------
    // Counts
    // ---------------------------------------------------------------------

    public function testCountAllIsBranchScoped(): void
    {
        $this->saved('A');
        $this->saved('B');
        $this->saved('C', branchId: self::OTHER_BRANCH);

        $this->assertSame(2, $this->repository->countAll(BranchId::fromInt(self::BRANCH)));
        $this->assertSame(1, $this->repository->countAll(BranchId::fromInt(self::OTHER_BRANCH)));
    }

    public function testCountActiveExcludesRetiredServices(): void
    {
        $this->saved('A');
        $id      = $this->saved('B');
        $service = $this->repository->get($id);
        $service->deactivate();
        $this->repository->save($service);

        $this->assertSame(2, $this->repository->countAll(BranchId::fromInt(self::BRANCH)));
        $this->assertSame(1, $this->repository->countActive(BranchId::fromInt(self::BRANCH)));
    }

    public function testCountsAreZeroForAnEmptyBranch(): void
    {
        $this->assertSame(0, $this->repository->countAll(BranchId::fromInt(self::BRANCH)));
        $this->assertSame(0, $this->repository->countActive(BranchId::fromInt(self::BRANCH)));
    }

    // ---------------------------------------------------------------------
    // Events
    // ---------------------------------------------------------------------

    public function testTheCreatedEventIsDispatchedWithTheRealId(): void
    {
        $service = $this->newService();
        $this->repository->save($service);

        $this->assertSame([ServiceCreated::class], $this->dispatched->dispatchedClasses());

        $event = $this->dispatched->dispatched[0];
        $this->assertInstanceOf(ServiceCreated::class, $event);
        $this->assertSame($service->requireId()->toInt(), $event->serviceId);
    }

    public function testAnUpdateEventIsDispatched(): void
    {
        $service = $this->newService();
        $this->repository->save($service);
        $this->dispatched->dispatched = [];

        $service->rename('Deluxe Wash');
        $this->repository->save($service);

        $this->assertSame([ServiceUpdated::class], $this->dispatched->dispatchedClasses());
    }

    public function testAPriceChangeDispatchesItsOwnEvent(): void
    {
        $service = $this->newService();
        $this->repository->save($service);
        $this->dispatched->dispatched = [];

        $service->changePrice(Money::fromMinorUnits(6000, Currency::fromCode('SAR')));
        $this->repository->save($service);

        $this->assertSame([ServicePriceChanged::class], $this->dispatched->dispatchedClasses());
    }

    public function testRetirementDispatchesItsEvent(): void
    {
        $service = $this->newService();
        $this->repository->save($service);
        $this->dispatched->dispatched = [];

        $service->deactivate();
        $this->repository->save($service);

        $this->assertSame([ServiceDeactivated::class], $this->dispatched->dispatchedClasses());
    }

    public function testTheAggregateHasNoBufferedEventsAfterASave(): void
    {
        $service = $this->newService();
        $this->repository->save($service);

        $this->assertFalse($service->hasRecordedEvents());
    }

    public function testSavingAnUnchangedServiceDispatchesNothing(): void
    {
        $service = $this->newService();
        $this->repository->save($service);
        $this->dispatched->dispatched = [];

        $this->repository->save($service);

        $this->assertSame([], $this->dispatched->dispatched);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * @param list<Service> $services
     *
     * @return list<string>
     */
    private function names(array $services): array
    {
        return array_map(static fn (Service $s): string => $s->name(), $services);
    }

    private function newService(
        string $name = 'Exterior Wash',
        int $branchId = self::BRANCH,
        int $minorUnits = 5000,
        int $duration = 30,
        ?string $description = null,
        bool $isPublic = true,
        int $displayOrder = 0,
        string $currency = 'SAR',
        ?DateTimeImmutable $now = null,
    ): Service {
        return Service::create(
            branchId: BranchId::fromInt($branchId),
            name: $name,
            price: Money::fromMinorUnits($minorUnits, Currency::fromCode($currency)),
            durationMinutes: $duration,
            description: $description,
            isPublic: $isPublic,
            displayOrder: $displayOrder,
            now: $now,
        );
    }

    private function saved(
        string $name,
        int $branchId = self::BRANCH,
        int $displayOrder = 0,
        int $minorUnits = 5000,
        int $duration = 30,
    ): ServiceId {
        $service = $this->newService(
            name: $name,
            branchId: $branchId,
            minorUnits: $minorUnits,
            duration: $duration,
            displayOrder: $displayOrder,
        );

        $this->repository->save($service);

        return $service->requireId();
    }
}
