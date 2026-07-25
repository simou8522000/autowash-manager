<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\WashBay;

use AutoWashManager\Core\Event\DeferringEventDispatcher;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\WashBay\Event\WashBayActivated;
use AutoWashManager\Domain\WashBay\Event\WashBayCreated;
use AutoWashManager\Domain\WashBay\Event\WashBayDeactivated;
use AutoWashManager\Domain\WashBay\Event\WashBayUpdated;
use AutoWashManager\Domain\WashBay\Exception\WashBayNotFoundException;
use AutoWashManager\Domain\WashBay\WashBay;
use AutoWashManager\Domain\WashBay\WashBayId;
use AutoWashManager\Domain\WashBay\WashBayStatus;
use AutoWashManager\Infrastructure\Persistence\WashBay\WashBayMapper;
use AutoWashManager\Infrastructure\Persistence\WashBay\WpdbWashBayRepository;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Integration tests for the wash bay repository over real SQL.
 *
 * Mirrors the Service and Staff repository suites: real mapper, real repository,
 * real dispatcher, real SQLite. Proves the branch scoping, the active-only
 * filter, the deterministic ordering and the label re-use behaviour that an
 * in-memory fake cannot.
 *
 * @covers \AutoWashManager\Infrastructure\Persistence\WashBay\WpdbWashBayRepository
 * @covers \AutoWashManager\Infrastructure\Persistence\WashBay\WashBayMapper
 */
final class WpdbWashBayRepositoryIntegrationTest extends IntegrationTestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;

    private WpdbWashBayRepository $repository;
    private RecordingDispatcher $dispatched;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dispatched = new RecordingDispatcher();

        $this->repository = new WpdbWashBayRepository(
            $this->wpdb,
            new NullLogger(),
            new WashBayMapper(),
            new DeferringEventDispatcher($this->dispatched),
        );
    }

    // ---------------------------------------------------------------------
    // Save and reload
    // ---------------------------------------------------------------------

    public function testSavingANewBayAssignsAnIdentifier(): void
    {
        $bay = $this->newBay();

        $this->repository->save($bay);

        $this->assertTrue($bay->isPersisted());
        $this->assertGreaterThan(0, $bay->requireId()->toInt());
    }

    public function testEveryFieldSurvivesARoundTrip(): void
    {
        $bay = $this->newBay(name: 'Bay 1', displayOrder: 3);
        $this->repository->save($bay);

        $loaded = $this->repository->get($bay->requireId());

        $this->assertSame(self::BRANCH, $loaded->branchId()->toInt());
        $this->assertSame('Bay 1', $loaded->name());
        $this->assertSame(3, $loaded->displayOrder());
        $this->assertTrue($loaded->isActive());
    }

    public function testReconstructionProducesAnIdenticalAggregate(): void
    {
        // Field-by-field equivalence, not identity: the loaded instance must be
        // indistinguishable from the saved one to every accessor the Domain
        // exposes.
        $now = new DateTimeImmutable('2026-07-24 06:15:00', new DateTimeZone('UTC'));
        $bay = $this->newBay(name: 'Detailing Pit', displayOrder: 7, now: $now);
        $this->repository->save($bay);

        $loaded = $this->repository->get($bay->requireId());

        $this->assertSame($bay->requireId()->toInt(), $loaded->requireId()->toInt());
        $this->assertSame($bay->branchId()->toInt(), $loaded->branchId()->toInt());
        $this->assertSame($bay->name(), $loaded->name());
        $this->assertSame($bay->status(), $loaded->status());
        $this->assertSame($bay->displayOrder(), $loaded->displayOrder());
        $this->assertSame($bay->createdAt()->getTimestamp(), $loaded->createdAt()->getTimestamp());
        $this->assertSame($bay->updatedAt()->getTimestamp(), $loaded->updatedAt()->getTimestamp());
    }

    public function testAReconstitutedBayCarriesNoEvents(): void
    {
        // Reconstitution is not a domain action; loading a row must never look
        // like a change that needs dispatching.
        $bay = $this->newBay();
        $this->repository->save($bay);

        $this->assertFalse($this->repository->get($bay->requireId())->hasRecordedEvents());
    }

    public function testANonLatinLabelSurvivesARoundTrip(): void
    {
        $bay = $this->newBay(name: 'مغسلة ١');
        $this->repository->save($bay);

        $this->assertSame('مغسلة ١', $this->repository->get($bay->requireId())->name());
    }

    public function testTimestampsRoundTripInUtc(): void
    {
        $now = new DateTimeImmutable('2026-07-24 06:15:00', new DateTimeZone('UTC'));
        $bay = $this->newBay(now: $now);
        $this->repository->save($bay);

        $loaded = $this->repository->get($bay->requireId());

        $this->assertSame($now->getTimestamp(), $loaded->createdAt()->getTimestamp());
        $this->assertSame($now->getTimestamp(), $loaded->updatedAt()->getTimestamp());
        $this->assertSame('UTC', $loaded->createdAt()->getTimezone()->getName());
    }

    public function testAZeroDisplayOrderIsPersistedAsZero(): void
    {
        // Guards against a falsy-value bug: 0 is a legitimate order, not "unset".
        $bay = $this->newBay(displayOrder: 0);
        $this->repository->save($bay);

        $this->assertSame(0, $this->repository->get($bay->requireId())->displayOrder());
    }

    // ---------------------------------------------------------------------
    // Update
    // ---------------------------------------------------------------------

    public function testARenameIsPersisted(): void
    {
        $bay = $this->newBay();
        $this->repository->save($bay);

        $bay->rename('Tunnel');
        $this->repository->save($bay);

        $this->assertSame('Tunnel', $this->repository->get($bay->requireId())->name());
    }

    public function testADisplayOrderChangeIsPersisted(): void
    {
        $bay = $this->newBay();
        $this->repository->save($bay);

        $bay->changeDisplayOrder(9);
        $this->repository->save($bay);

        $this->assertSame(9, $this->repository->get($bay->requireId())->displayOrder());
    }

    public function testDeactivationIsPersisted(): void
    {
        $bay = $this->newBay();
        $this->repository->save($bay);

        $bay->deactivate();
        $this->repository->save($bay);

        $loaded = $this->repository->get($bay->requireId());

        $this->assertFalse($loaded->isActive());
        $this->assertSame(WashBayStatus::Inactive, $loaded->status());
    }

    public function testActivationIsPersisted(): void
    {
        $bay = $this->newBay();
        $this->repository->save($bay);
        $bay->deactivate();
        $this->repository->save($bay);

        $bay->activate();
        $this->repository->save($bay);

        $loaded = $this->repository->get($bay->requireId());

        $this->assertTrue($loaded->isActive());
        $this->assertSame(WashBayStatus::Active, $loaded->status());
    }

    public function testUpdatingDoesNotCreateASecondRow(): void
    {
        $bay = $this->newBay();
        $this->repository->save($bay);
        $bay->rename('Tunnel');
        $this->repository->save($bay);

        $this->assertSame(1, $this->repository->countAll(BranchId::fromInt(self::BRANCH)));
    }

    public function testUpdatedAtAdvancesButCreatedAtDoesNot(): void
    {
        $created = new DateTimeImmutable('2026-07-01 08:00:00', new DateTimeZone('UTC'));
        $bay     = $this->newBay(now: $created);
        $this->repository->save($bay);

        $bay->rename('Tunnel', new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC')));
        $this->repository->save($bay);

        $loaded = $this->repository->get($bay->requireId());

        $this->assertSame($created->getTimestamp(), $loaded->createdAt()->getTimestamp());
        $this->assertGreaterThan($created->getTimestamp(), $loaded->updatedAt()->getTimestamp());
    }

    public function testTheBranchIsNotRewrittenByAnUpdate(): void
    {
        $bay = $this->newBay(branchId: self::OTHER_BRANCH);
        $this->repository->save($bay);

        $bay->rename('Tunnel');
        $this->repository->save($bay);

        $this->assertSame(self::OTHER_BRANCH, $this->repository->get($bay->requireId())->branchId()->toInt());
    }

    // ---------------------------------------------------------------------
    // Not found
    // ---------------------------------------------------------------------

    public function testFindReturnsNullForAnUnknownId(): void
    {
        $this->assertNull($this->repository->find(WashBayId::fromInt(999)));
    }

    public function testGetThrowsForAnUnknownId(): void
    {
        $this->expectException(WashBayNotFoundException::class);

        $this->repository->get(WashBayId::fromInt(999));
    }

    public function testALookupByIdIsUnscoped(): void
    {
        // The surrogate id is globally unique, so it cannot leak a list;
        // authorising the branch is an application concern.
        $bay = $this->newBay(branchId: self::OTHER_BRANCH);
        $this->repository->save($bay);

        $this->assertNotNull($this->repository->find($bay->requireId()));
    }

    // ---------------------------------------------------------------------
    // activeNameExists
    // ---------------------------------------------------------------------

    public function testActiveNameExistsFindsAnActiveBay(): void
    {
        $this->saved('Bay 1');

        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'Bay 1')
        );
    }

    public function testActiveNameExistsIsFalseForAnUnusedLabel(): void
    {
        $this->saved('Bay 1');

        $this->assertFalse(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'Tunnel')
        );
    }

    public function testADecommissionedBayDoesNotHoldItsLabel(): void
    {
        // This is what makes decommission-and-rebuild work, and why there is no
        // database UNIQUE on the label.
        $id  = $this->saved('Bay 1');
        $bay = $this->repository->get($id);
        $bay->deactivate();
        $this->repository->save($bay);

        $this->assertFalse(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'Bay 1')
        );
    }

    public function testAReactivatedBayHoldsItsLabelAgain(): void
    {
        $id  = $this->saved('Bay 1');
        $bay = $this->repository->get($id);
        $bay->deactivate();
        $this->repository->save($bay);

        $bay = $this->repository->get($id);
        $bay->activate();
        $this->repository->save($bay);

        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'Bay 1')
        );
    }

    public function testActiveNameExistsIsBranchScoped(): void
    {
        $this->saved('Bay 1', branchId: self::OTHER_BRANCH);

        $this->assertFalse(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'Bay 1')
        );
        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::OTHER_BRANCH), 'Bay 1')
        );
    }

    public function testActiveNameExistsCanExcludeTheBayItself(): void
    {
        $id = $this->saved('Bay 1');

        $this->assertFalse(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'Bay 1', $id),
            'A bay must not collide with itself when it keeps its own label.'
        );
    }

    public function testExcludingOneBayStillFindsAnother(): void
    {
        $first = $this->saved('Bay 1');
        $spare = $this->saved('Spare');

        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'Bay 1', $spare),
            'Excluding an unrelated bay must not hide the real conflict.'
        );
        $this->assertNotSame($first->toInt(), $spare->toInt());
    }

    public function testTwoDecommissionedBaysMayShareALabel(): void
    {
        // The rule guards ACTIVE bays only, so a label recycled twice leaves two
        // inactive rows behind — legitimate data a UNIQUE constraint would have
        // rejected.
        $first = $this->saved('Bay 1');
        $bay   = $this->repository->get($first);
        $bay->deactivate();
        $this->repository->save($bay);

        $second = $this->saved('Bay 1');
        $bay    = $this->repository->get($second);
        $bay->deactivate();
        $this->repository->save($bay);

        $this->assertSame(2, $this->repository->countAll(BranchId::fromInt(self::BRANCH)));
        $this->assertSame(0, $this->repository->countActive(BranchId::fromInt(self::BRANCH)));
    }

    public function testTheDuplicateCheckIsCaseInsensitive(): void
    {
        // The defect TD-3 fixes, over real SQL. Before the canonical column this
        // returned false on SQLite and true on MySQL under a _ci collation — the
        // suite asserted semantics the product did not ship.
        $this->saved('Bay 1');

        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'BAY 1')
        );
        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'bay 1')
        );
    }

    public function testTheDuplicateCheckIgnoresSurroundingAndRepeatedWhitespace(): void
    {
        $this->saved('Bay 1');

        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), '  Bay   1 ')
        );
    }

    public function testACaseVariantIsStillFreeOnceTheBayIsDecommissioned(): void
    {
        // Canonicalising must not break the decommission-and-rebuild cycle.
        $id  = $this->saved('Bay 1');
        $bay = $this->repository->get($id);
        $bay->deactivate();
        $this->repository->save($bay);

        $this->assertFalse(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'BAY 1')
        );
    }

    public function testARenameKeepsTheStoredComparableFormInStep(): void
    {
        // The column is written on every save, so a rename must move the match
        // with it — an update that wrote only `name` would leave the old label
        // still blocking new bays.
        $id  = $this->saved('Bay 1');
        $bay = $this->repository->get($id);
        $bay->rename('Tunnel');
        $this->repository->save($bay);

        $this->assertFalse(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'bay 1')
        );
        $this->assertTrue(
            $this->repository->activeNameExists(BranchId::fromInt(self::BRANCH), 'TUNNEL')
        );
    }

    // ---------------------------------------------------------------------
    // Collections, ordering and pagination
    // ---------------------------------------------------------------------

    public function testFindAllIncludesDecommissionedBays(): void
    {
        $this->saved('Bay 1');
        $id  = $this->saved('Bay 2');
        $bay = $this->repository->get($id);
        $bay->deactivate();
        $this->repository->save($bay);

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(2, $page->total);
    }

    public function testFindAllIsBranchScoped(): void
    {
        $this->saved('Mine');
        $this->saved('Theirs', branchId: self::OTHER_BRANCH);

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(1, $page->total);
        $this->assertSame('Mine', $page->items[0]->name());
    }

    public function testFindActiveExcludesDecommissionedBays(): void
    {
        $this->saved('Bay 1');
        $id  = $this->saved('Bay 2');
        $bay = $this->repository->get($id);
        $bay->deactivate();
        $this->repository->save($bay);

        $page = $this->repository->findActive(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(1, $page->total);
        $this->assertSame('Bay 1', $page->items[0]->name());
    }

    public function testFindActiveIsBranchScoped(): void
    {
        $this->saved('Mine');
        $this->saved('Theirs', branchId: self::OTHER_BRANCH);

        $page = $this->repository->findActive(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(1, $page->total);
    }

    public function testAReactivatedBayReappearsInFindActive(): void
    {
        $id  = $this->saved('Bay 1');
        $bay = $this->repository->get($id);
        $bay->deactivate();
        $this->repository->save($bay);

        $bay = $this->repository->get($id);
        $bay->activate();
        $this->repository->save($bay);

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

    public function testEqualDisplayOrdersBreakTiesByLabel(): void
    {
        // Display order is deliberately not unique. Without a deterministic
        // tiebreak a page of equally-ordered bays would shuffle between requests
        // and pagination would silently drop rows.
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

    public function testCountActiveExcludesDecommissionedBays(): void
    {
        $this->saved('A');
        $id  = $this->saved('B');
        $bay = $this->repository->get($id);
        $bay->deactivate();
        $this->repository->save($bay);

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
        $bay = $this->newBay();
        $this->repository->save($bay);

        $this->assertSame([WashBayCreated::class], $this->dispatched->dispatchedClasses());

        $event = $this->dispatched->dispatched[0];
        $this->assertInstanceOf(WashBayCreated::class, $event);
        $this->assertSame($bay->requireId()->toInt(), $event->washBayId);
    }

    public function testAnUpdateEventIsDispatched(): void
    {
        $bay = $this->newBay();
        $this->repository->save($bay);
        $this->dispatched->dispatched = [];

        $bay->rename('Tunnel');
        $this->repository->save($bay);

        $this->assertSame([WashBayUpdated::class], $this->dispatched->dispatchedClasses());
    }

    public function testDeactivationDispatchesItsEvent(): void
    {
        $bay = $this->newBay();
        $this->repository->save($bay);
        $this->dispatched->dispatched = [];

        $bay->deactivate();
        $this->repository->save($bay);

        $this->assertSame([WashBayDeactivated::class], $this->dispatched->dispatchedClasses());
    }

    public function testActivationDispatchesItsEvent(): void
    {
        $bay = $this->newBay();
        $this->repository->save($bay);
        $bay->deactivate();
        $this->repository->save($bay);
        $this->dispatched->dispatched = [];

        $bay->activate();
        $this->repository->save($bay);

        $this->assertSame([WashBayActivated::class], $this->dispatched->dispatchedClasses());
    }

    public function testTheAggregateHasNoBufferedEventsAfterASave(): void
    {
        $bay = $this->newBay();
        $this->repository->save($bay);

        $this->assertFalse($bay->hasRecordedEvents());
    }

    public function testSavingAnUnchangedRecordDispatchesNothing(): void
    {
        $bay = $this->newBay();
        $this->repository->save($bay);
        $this->dispatched->dispatched = [];

        $this->repository->save($bay);

        $this->assertSame([], $this->dispatched->dispatched);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * @param list<WashBay> $bays
     *
     * @return list<string>
     */
    private function names(array $bays): array
    {
        return array_map(static fn (WashBay $b): string => $b->name(), $bays);
    }

    private function newBay(
        string $name = 'Bay 1',
        int $branchId = self::BRANCH,
        int $displayOrder = 0,
        ?DateTimeImmutable $now = null,
    ): WashBay {
        return WashBay::create(
            branchId: BranchId::fromInt($branchId),
            name: $name,
            displayOrder: $displayOrder,
            now: $now,
        );
    }

    private function saved(
        string $name,
        int $branchId = self::BRANCH,
        int $displayOrder = 0,
    ): WashBayId {
        $bay = $this->newBay(name: $name, branchId: $branchId, displayOrder: $displayOrder);

        $this->repository->save($bay);

        return $bay->requireId();
    }
}
