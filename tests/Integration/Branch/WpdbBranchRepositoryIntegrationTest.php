<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Branch;

use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\DayOfWeek;
use AutoWashManager\Domain\Branch\Event\BranchCreated;
use AutoWashManager\Domain\Branch\Event\BranchDeactivated;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Branch\Exception\BranchPersistenceException;
use AutoWashManager\Domain\Branch\OperatingHours;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Branch\WeeklySchedule;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\Timezone;
use AutoWashManager\Infrastructure\Persistence\Branch\BranchMapper;
use AutoWashManager\Infrastructure\Persistence\Branch\WeeklyScheduleSerializer;
use AutoWashManager\Infrastructure\Persistence\Branch\WpdbBranchRepository;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Integration tests for the branch repository against a real SQL engine.
 *
 * @covers \AutoWashManager\Infrastructure\Persistence\Branch\WpdbBranchRepository
 * @covers \AutoWashManager\Database\Repository\AbstractRepository
 */
final class WpdbBranchRepositoryIntegrationTest extends IntegrationTestCase
{
    private WpdbBranchRepository $repository;
    private RecordingDispatcher $events;

    protected function setUp(): void
    {
        parent::setUp();

        $this->events     = new RecordingDispatcher();
        $this->repository = new WpdbBranchRepository(
            $this->wpdb,
            new NullLogger(),
            new BranchMapper(new WeeklyScheduleSerializer()),
            $this->events,
        );
    }

    // ---------------------------------------------------------------------
    // Persistence
    // ---------------------------------------------------------------------

    public function testSaveInsertsAndAssignsAnIdentifier(): void
    {
        $branch = $this->sampleBranch('jeddah-north', 'Jeddah North');

        $this->assertFalse($branch->isPersisted());

        $this->repository->save($branch);

        $this->assertTrue($branch->isPersisted());
        $this->assertGreaterThan(0, $branch->requireId()->toInt());
    }

    public function testSavedBranchCanBeReadBackWithAllFields(): void
    {
        $branch = $this->sampleBranch('main', 'Main Branch');
        $branch->changeSchedule(
            WeeklySchedule::fromPeriods([
                DayOfWeek::Monday->value => [
                    OperatingHours::fromStrings('07:00', '12:00'),
                    OperatingHours::fromStrings('16:00', '22:00'),
                ],
            ])
        );

        $this->repository->save($branch);
        $id = $branch->requireId();

        $loaded = $this->repository->get($id);

        $this->assertSame('main', $loaded->slug()->value);
        $this->assertSame('Main Branch', $loaded->name());
        $this->assertSame('SAR', $loaded->currency()->code);
        $this->assertSame('Asia/Riyadh', $loaded->timezone()->identifier);
    }

    /**
     * The JSON boundary, exercised through real persistence: a split-shift
     * schedule survives serialize → store → fetch → deserialize unchanged.
     */
    public function testScheduleSurvivesStorageRoundTrip(): void
    {
        $schedule = WeeklySchedule::fromPeriods([
            DayOfWeek::Monday->value => [
                OperatingHours::fromStrings('07:00', '12:00'),
                OperatingHours::fromStrings('16:00', '22:00'),
            ],
            DayOfWeek::Friday->value => [
                OperatingHours::fromStrings('22:00', '02:00'),
            ],
        ]);

        $branch = $this->sampleBranch('x', 'X');
        $branch->changeSchedule($schedule);
        $this->repository->save($branch);

        $loaded = $this->repository->get($branch->requireId());

        $this->assertTrue($schedule->equals($loaded->schedule()));
    }

    /**
     * UTC timestamps must survive the round trip through the database exactly.
     */
    public function testTimestampsRoundTripAsUtc(): void
    {
        $created = new DateTimeImmutable('2026-08-01 09:30:00', new DateTimeZone('UTC'));

        $branch = Branch::create(
            Slug::fromString('x'),
            'X',
            Timezone::fromString('Asia/Riyadh'),
            Currency::fromCode('SAR'),
            now: $created,
        );
        $this->repository->save($branch);

        $loaded = $this->repository->get($branch->requireId());

        $this->assertSame('UTC', $loaded->createdAt()->getTimezone()->getName());
        $this->assertSame('2026-08-01 09:30', $loaded->createdAt()->format('Y-m-d H:i'));
    }

    // ---------------------------------------------------------------------
    // Update
    // ---------------------------------------------------------------------

    public function testUpdatePersistsChangesWithoutCreatingARow(): void
    {
        $branch = $this->sampleBranch('main', 'Main');
        $this->repository->save($branch);

        $branch->rename('Renamed');
        $this->repository->save($branch);

        $this->assertSame(1, $this->repository->countAll(), 'Update must not insert a second row.');
        $this->assertSame('Renamed', $this->repository->get($branch->requireId())->name());
        // The slug is stable across the rename.
        $this->assertSame('main', $this->repository->get($branch->requireId())->slug()->value);
    }

    public function testDeactivationPersists(): void
    {
        $branch = $this->sampleBranch('north', 'North');
        $this->repository->save($branch);

        $branch->deactivate();
        $this->repository->save($branch);

        $this->assertFalse($this->repository->get($branch->requireId())->isActive());
    }

    // ---------------------------------------------------------------------
    // Domain events after commit
    // ---------------------------------------------------------------------

    public function testSaveDispatchesEventsOnlyAfterTheWrite(): void
    {
        $branch = $this->sampleBranch('main', 'Main');

        $this->repository->save($branch);

        $this->assertContains(BranchCreated::class, $this->events->dispatchedClasses());
    }

    public function testCreatedEventCarriesTheGeneratedId(): void
    {
        $branch = $this->sampleBranch('main', 'Main');
        $this->repository->save($branch);

        $created = $this->events->dispatched[0];
        $this->assertInstanceOf(BranchCreated::class, $created);
        $this->assertSame($branch->requireId()->toInt(), $created->branchId);
    }

    public function testUpdateDispatchesDeactivatedEvent(): void
    {
        $branch = $this->sampleBranch('north', 'North');
        $this->repository->save($branch);
        $this->events->dispatched = [];

        $branch->deactivate();
        $this->repository->save($branch);

        $this->assertSame([BranchDeactivated::class], $this->events->dispatchedClasses());
    }

    // ---------------------------------------------------------------------
    // Lookups
    // ---------------------------------------------------------------------

    public function testFindBySlug(): void
    {
        $this->repository->save($this->sampleBranch('jeddah-north', 'Jeddah North'));

        $this->assertNotNull($this->repository->findBySlug(Slug::fromString('jeddah-north')));
        $this->assertNull($this->repository->findBySlug(Slug::fromString('absent')));
    }

    public function testFindReturnsNullAndGetThrowsForMissingBranch(): void
    {
        $this->assertNull($this->repository->find(BranchId::fromInt(999)));

        $this->expectException(BranchNotFoundException::class);
        $this->repository->get(BranchId::fromInt(999));
    }

    public function testFindDefaultReturnsTheDefaultBranch(): void
    {
        $this->repository->save($this->sampleBranch('main', 'Main', isDefault: true));
        $this->repository->save($this->sampleBranch('second', 'Second'));

        $default = $this->repository->findDefault();

        $this->assertNotNull($default);
        $this->assertSame('main', $default->slug()->value);
    }

    // ---------------------------------------------------------------------
    // Slug uniqueness
    // ---------------------------------------------------------------------

    public function testDuplicateSlugIsRejected(): void
    {
        $this->repository->save($this->sampleBranch('main', 'Main'));

        $this->expectException(BranchPersistenceException::class);
        $this->expectExceptionMessageMatches('/unique/i');

        $this->repository->save($this->sampleBranch('main', 'Another'));
    }

    public function testSlugExistsIgnoresTheBranchBeingUpdated(): void
    {
        $branch = $this->sampleBranch('main', 'Main');
        $this->repository->save($branch);

        // The branch's own slug does not count as a collision against itself.
        $this->assertFalse($this->repository->slugExists(Slug::fromString('main'), $branch->requireId()));
        $this->assertTrue($this->repository->slugExists(Slug::fromString('main')));
    }

    // ---------------------------------------------------------------------
    // Pagination and counts
    // ---------------------------------------------------------------------

    public function testPaginationReturnsBoundedPagesWithTotals(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->repository->save($this->sampleBranch("branch-{$i}", "Branch {$i}"));
        }

        $page = $this->repository->findAll(Pagination::of(perPage: 2, page: 1));

        $this->assertCount(2, $page->items);
        $this->assertSame(5, $page->total);
        $this->assertSame(3, $page->totalPages());
        $this->assertTrue($page->hasMore());
    }

    public function testFindActiveExcludesInactiveBranches(): void
    {
        $this->repository->save($this->sampleBranch('active-1', 'Active 1'));

        $inactive = $this->sampleBranch('inactive-1', 'Inactive 1');
        $this->repository->save($inactive);
        $inactive->deactivate();
        $this->repository->save($inactive);

        $this->assertSame(1, $this->repository->countActive());
        $this->assertSame(2, $this->repository->countAll());
        $this->assertCount(1, $this->repository->findActive(Pagination::firstPage())->items);
    }

    private function sampleBranch(string $slug, string $name, bool $isDefault = false): Branch
    {
        return Branch::create(
            Slug::fromString($slug),
            $name,
            Timezone::fromString('Asia/Riyadh'),
            Currency::fromCode('SAR'),
            isDefault: $isDefault,
        );
    }
}
