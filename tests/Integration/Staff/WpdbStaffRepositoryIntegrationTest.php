<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Staff;

use AutoWashManager\Core\Event\DeferringEventDispatcher;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Staff\Event\StaffCreated;
use AutoWashManager\Domain\Staff\Event\StaffDeactivated;
use AutoWashManager\Domain\Staff\Event\StaffUpdated;
use AutoWashManager\Domain\Staff\Exception\StaffNotFoundException;
use AutoWashManager\Domain\Staff\Staff;
use AutoWashManager\Domain\Staff\StaffId;
use AutoWashManager\Infrastructure\Persistence\Staff\StaffMapper;
use AutoWashManager\Infrastructure\Persistence\Staff\WpdbStaffRepository;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Integration tests for the staff repository over real SQL.
 *
 * Mirrors the Vehicle and Service repository suites: real mapper, real
 * repository, real dispatcher, real SQLite. Proves the branch scoping, the
 * active-only filter, the deterministic ordering and the nullable-phone round
 * trip that the in-memory fake cannot.
 *
 * @covers \AutoWashManager\Infrastructure\Persistence\Staff\WpdbStaffRepository
 * @covers \AutoWashManager\Infrastructure\Persistence\Staff\StaffMapper
 */
final class WpdbStaffRepositoryIntegrationTest extends IntegrationTestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;

    private WpdbStaffRepository $repository;
    private RecordingDispatcher $dispatched;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dispatched = new RecordingDispatcher();

        $this->repository = new WpdbStaffRepository(
            $this->wpdb,
            new NullLogger(),
            new StaffMapper(),
            new DeferringEventDispatcher($this->dispatched),
        );
    }

    // ---------------------------------------------------------------------
    // Save and reload
    // ---------------------------------------------------------------------

    public function testSavingANewStaffMemberAssignsAnIdentifier(): void
    {
        $staff = $this->newStaff();

        $this->repository->save($staff);

        $this->assertTrue($staff->isPersisted());
        $this->assertGreaterThan(0, $staff->requireId()->toInt());
    }

    public function testEveryFieldSurvivesARoundTrip(): void
    {
        $staff = $this->newStaff(name: 'Sara Ahmed', phone: $this->phone(), displayOrder: 3);
        $this->repository->save($staff);

        $loaded = $this->repository->get($staff->requireId());

        $this->assertSame(self::BRANCH, $loaded->branchId()->toInt());
        $this->assertSame('Sara Ahmed', $loaded->fullName());
        $this->assertTrue($loaded->hasPhone());
        $this->assertTrue($loaded->phone()->equals($this->phone()));
        $this->assertSame(3, $loaded->displayOrder());
        $this->assertTrue($loaded->isActive());
    }

    public function testRoleAndCommissionRoundTrip(): void
    {
        $staff = Staff::create(
            branchId: BranchId::fromInt(self::BRANCH),
            fullName: 'Omar',
            role: 'Detailer',
            commissionPct: 12,
        );
        $this->repository->save($staff);

        $loaded = $this->repository->get($staff->requireId());

        $this->assertSame('Detailer', $loaded->role());
        $this->assertSame(12, $loaded->commissionPct());
    }

    public function testRoleAndCommissionDefaultToNullAndZero(): void
    {
        $staff = Staff::create(branchId: BranchId::fromInt(self::BRANCH), fullName: 'Ali');
        $this->repository->save($staff);

        $loaded = $this->repository->get($staff->requireId());

        $this->assertNull($loaded->role());
        $this->assertSame(0, $loaded->commissionPct());
    }

    public function testAnAbsentPhoneRoundTripsAsNull(): void
    {
        // The one thing this mapper must get right: no number must come back as
        // null, not as an empty PhoneNumber.
        $staff = $this->newStaff();
        $this->repository->save($staff);

        $loaded = $this->repository->get($staff->requireId());

        $this->assertNull($loaded->phone());
        $this->assertFalse($loaded->hasPhone());
    }

    public function testThePhoneIsStoredInCanonicalForm(): void
    {
        $staff = $this->newStaff(phone: PhoneNumber::fromInput('+966 50 000 0123'));
        $this->repository->save($staff);

        $this->assertSame(
            '+966500000123',
            $this->repository->get($staff->requireId())->phone()->e164
        );
    }

    public function testANonLatinNameSurvivesARoundTrip(): void
    {
        $staff = $this->newStaff(name: 'سارة أحمد');
        $this->repository->save($staff);

        $this->assertSame('سارة أحمد', $this->repository->get($staff->requireId())->fullName());
    }

    public function testTimestampsRoundTripInUtc(): void
    {
        $now   = new DateTimeImmutable('2026-07-24 06:15:00', new DateTimeZone('UTC'));
        $staff = $this->newStaff(now: $now);
        $this->repository->save($staff);

        $loaded = $this->repository->get($staff->requireId());

        $this->assertSame($now->getTimestamp(), $loaded->createdAt()->getTimestamp());
        $this->assertSame($now->getTimestamp(), $loaded->updatedAt()->getTimestamp());
        $this->assertSame('UTC', $loaded->createdAt()->getTimezone()->getName());
    }

    // ---------------------------------------------------------------------
    // Update
    // ---------------------------------------------------------------------

    public function testARenameIsPersisted(): void
    {
        $staff = $this->newStaff();
        $this->repository->save($staff);

        $staff->rename('Sara Al-Otaibi');
        $this->repository->save($staff);

        $this->assertSame('Sara Al-Otaibi', $this->repository->get($staff->requireId())->fullName());
    }

    public function testAddingAPhoneLaterIsPersisted(): void
    {
        $staff = $this->newStaff();
        $this->repository->save($staff);

        $staff->changePhone($this->phone());
        $this->repository->save($staff);

        $this->assertTrue($this->repository->get($staff->requireId())->hasPhone());
    }

    public function testClearingAPhoneIsPersistedAsNull(): void
    {
        $staff = $this->newStaff(phone: $this->phone());
        $this->repository->save($staff);

        $staff->changePhone(null);
        $this->repository->save($staff);

        $this->assertNull($this->repository->get($staff->requireId())->phone());
    }

    public function testDeactivationIsPersisted(): void
    {
        $staff = $this->newStaff();
        $this->repository->save($staff);

        $staff->deactivate();
        $this->repository->save($staff);

        $this->assertFalse($this->repository->get($staff->requireId())->isActive());
    }

    public function testUpdatingDoesNotCreateASecondRow(): void
    {
        $staff = $this->newStaff();
        $this->repository->save($staff);
        $staff->rename('Sara Al-Otaibi');
        $this->repository->save($staff);

        $this->assertSame(1, $this->repository->countAll(BranchId::fromInt(self::BRANCH)));
    }

    public function testUpdatedAtAdvancesButCreatedAtDoesNot(): void
    {
        $created = new DateTimeImmutable('2026-07-01 08:00:00', new DateTimeZone('UTC'));
        $staff   = $this->newStaff(now: $created);
        $this->repository->save($staff);

        $staff->rename('Sara Al-Otaibi', new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC')));
        $this->repository->save($staff);

        $loaded = $this->repository->get($staff->requireId());

        $this->assertSame($created->getTimestamp(), $loaded->createdAt()->getTimestamp());
        $this->assertGreaterThan($created->getTimestamp(), $loaded->updatedAt()->getTimestamp());
    }

    // ---------------------------------------------------------------------
    // Not found
    // ---------------------------------------------------------------------

    public function testFindReturnsNullForAnUnknownId(): void
    {
        $this->assertNull($this->repository->find(StaffId::fromInt(999)));
    }

    public function testGetThrowsForAnUnknownId(): void
    {
        $this->expectException(StaffNotFoundException::class);

        $this->repository->get(StaffId::fromInt(999));
    }

    public function testALookupByIdIsUnscoped(): void
    {
        // The surrogate id is globally unique, so it cannot leak a list;
        // authorising the branch is an application concern.
        $staff = $this->newStaff(branchId: self::OTHER_BRANCH);
        $this->repository->save($staff);

        $this->assertNotNull($this->repository->find($staff->requireId()));
    }

    // ---------------------------------------------------------------------
    // Collections, ordering and pagination
    // ---------------------------------------------------------------------

    public function testFindAllIncludesFormerStaff(): void
    {
        $this->saved('Active Person');
        $id    = $this->saved('Former Person');
        $staff = $this->repository->get($id);
        $staff->deactivate();
        $this->repository->save($staff);

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(2, $page->total);
    }

    public function testFindAllIsBranchScoped(): void
    {
        $this->saved('Mine');
        $this->saved('Theirs', branchId: self::OTHER_BRANCH);

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(1, $page->total);
        $this->assertSame('Mine', $page->items[0]->fullName());
    }

    public function testFindActiveExcludesFormerStaff(): void
    {
        $this->saved('Active Person');
        $id    = $this->saved('Former Person');
        $staff = $this->repository->get($id);
        $staff->deactivate();
        $this->repository->save($staff);

        $page = $this->repository->findActive(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(1, $page->total);
        $this->assertSame('Active Person', $page->items[0]->fullName());
    }

    public function testFindActiveIsBranchScoped(): void
    {
        $this->saved('Mine');
        $this->saved('Theirs', branchId: self::OTHER_BRANCH);

        $page = $this->repository->findActive(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(1, $page->total);
    }

    public function testAReactivatedMemberReappearsInFindActive(): void
    {
        $id    = $this->saved('Returner');
        $staff = $this->repository->get($id);
        $staff->deactivate();
        $this->repository->save($staff);

        $staff = $this->repository->get($id);
        $staff->activate();
        $this->repository->save($staff);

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
        // Without a deterministic tiebreak a page of equally-ordered staff would
        // shuffle between requests and pagination would drop rows.
        $this->saved('Charlie', displayOrder: 0);
        $this->saved('Alpha', displayOrder: 0);
        $this->saved('Bravo', displayOrder: 0);

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(['Alpha', 'Bravo', 'Charlie'], $this->names($page->items));
    }

    public function testTwoStaffSharingANameAreBothReturned(): void
    {
        // There is no uniqueness rule; both rows must survive and be listed.
        $this->saved('John Smith', displayOrder: 0);
        $this->saved('John Smith', displayOrder: 1);

        $page = $this->repository->findAll(BranchId::fromInt(self::BRANCH), Pagination::firstPage());

        $this->assertSame(2, $page->total);
        $this->assertSame(['John Smith', 'John Smith'], $this->names($page->items));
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

    public function testCountActiveExcludesFormerStaff(): void
    {
        $this->saved('A');
        $id    = $this->saved('B');
        $staff = $this->repository->get($id);
        $staff->deactivate();
        $this->repository->save($staff);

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
        $staff = $this->newStaff();
        $this->repository->save($staff);

        $this->assertSame([StaffCreated::class], $this->dispatched->dispatchedClasses());

        $event = $this->dispatched->dispatched[0];
        $this->assertInstanceOf(StaffCreated::class, $event);
        $this->assertSame($staff->requireId()->toInt(), $event->staffId);
    }

    public function testAnUpdateEventIsDispatched(): void
    {
        $staff = $this->newStaff();
        $this->repository->save($staff);
        $this->dispatched->dispatched = [];

        $staff->rename('Sara Al-Otaibi');
        $this->repository->save($staff);

        $this->assertSame([StaffUpdated::class], $this->dispatched->dispatchedClasses());
    }

    public function testDeactivationDispatchesItsEvent(): void
    {
        $staff = $this->newStaff();
        $this->repository->save($staff);
        $this->dispatched->dispatched = [];

        $staff->deactivate();
        $this->repository->save($staff);

        $this->assertSame([StaffDeactivated::class], $this->dispatched->dispatchedClasses());
    }

    public function testTheAggregateHasNoBufferedEventsAfterASave(): void
    {
        $staff = $this->newStaff();
        $this->repository->save($staff);

        $this->assertFalse($staff->hasRecordedEvents());
    }

    public function testSavingAnUnchangedRecordDispatchesNothing(): void
    {
        $staff = $this->newStaff();
        $this->repository->save($staff);
        $this->dispatched->dispatched = [];

        $this->repository->save($staff);

        $this->assertSame([], $this->dispatched->dispatched);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function phone(string $input = '+966500000123'): PhoneNumber
    {
        return PhoneNumber::fromInput($input);
    }

    /**
     * @param list<Staff> $members
     *
     * @return list<string>
     */
    private function names(array $members): array
    {
        return array_map(static fn (Staff $s): string => $s->fullName(), $members);
    }

    private function newStaff(
        string $name = 'Sara Ahmed',
        int $branchId = self::BRANCH,
        ?PhoneNumber $phone = null,
        int $displayOrder = 0,
        ?DateTimeImmutable $now = null,
    ): Staff {
        return Staff::create(
            branchId: BranchId::fromInt($branchId),
            fullName: $name,
            phone: $phone,
            displayOrder: $displayOrder,
            now: $now,
        );
    }

    private function saved(
        string $name,
        int $branchId = self::BRANCH,
        int $displayOrder = 0,
    ): StaffId {
        $staff = $this->newStaff(name: $name, branchId: $branchId, displayOrder: $displayOrder);

        $this->repository->save($staff);

        return $staff->requireId();
    }
}
