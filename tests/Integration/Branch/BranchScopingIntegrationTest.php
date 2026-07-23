<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Branch;

use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;

// The scoping fixture (ScopedThing + its repository) is colocated with the only
// test that uses it.
// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses

/**
 * Proves that AbstractRepository's branch scoping actually filters at the
 * database level.
 *
 * Branch itself is unscoped (a branch has no parent branch), so scoping is
 * exercised here through a minimal test-only repository over a scoped table.
 * This is the reusable behaviour every future repository — Customer, Vehicle,
 * Booking — inherits, so it is the single most important thing in the slice to
 * verify against real SQL.
 *
 * @covers \AutoWashManager\Database\Repository\AbstractRepository
 */
final class BranchScopingIntegrationTest extends IntegrationTestCase
{
    private ScopedThingRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createScopedTable('awm_things');
        $this->repository = new ScopedThingRepository($this->wpdb, new NullLogger());

        // Two branches, three rows: two for branch 1, one for branch 2.
        $this->repository->add(BranchId::fromInt(1), 'one-a');
        $this->repository->add(BranchId::fromInt(1), 'one-b');
        $this->repository->add(BranchId::fromInt(2), 'two-a');
    }

    public function testScopedReadReturnsOnlyTheGivenBranchesRows(): void
    {
        $branchOne = $this->repository->forBranch(BranchId::fromInt(1), Pagination::firstPage());
        $branchTwo = $this->repository->forBranch(BranchId::fromInt(2), Pagination::firstPage());

        $this->assertSame(2, $branchOne['total']);
        $this->assertSame(1, $branchTwo['total']);
    }

    public function testScopedCountIsBranchLocal(): void
    {
        $this->assertSame(2, $this->repository->countForBranch(BranchId::fromInt(1)));
        $this->assertSame(1, $this->repository->countForBranch(BranchId::fromInt(2)));
    }

    /**
     * The explicit escape hatch sees every branch — which is exactly why it must
     * be a differently named method that shows up in a diff.
     */
    public function testUnscopedReadCrossesAllBranches(): void
    {
        $this->assertSame(3, $this->repository->countEverywhere());
    }

    public function testAnEmptyBranchReturnsNothing(): void
    {
        $this->assertSame(0, $this->repository->countForBranch(BranchId::fromInt(99)));
    }
}

/**
 * A trivial entity for the scoping fixture.
 */
final class ScopedThing
{
    public function __construct(
        public readonly int $id,
        public readonly int $branchId,
        public readonly string $label,
    ) {
    }
}

/**
 * Minimal repository exposing AbstractRepository's protected scoping helpers.
 *
 * @extends AbstractRepository<ScopedThing>
 */
final class ScopedThingRepository extends AbstractRepository
{
    protected function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'awm_things';
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): ScopedThing
    {
        return new ScopedThing(
            (int) $row['id'],
            (int) $row['branch_id'],
            (string) $row['label'],
        );
    }

    public function add(BranchId $branchId, string $label): void
    {
        $this->insertRow(
            ['branch_id' => $branchId->toInt(), 'label' => $label],
            ['%d', '%s']
        );
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function forBranch(BranchId $branchId, Pagination $pagination): array
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        return $this->fetchPage($where, $params, '`id` ASC', $pagination);
    }

    public function countForBranch(BranchId $branchId): int
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        return $this->countWhere($where, $params);
    }

    public function countEverywhere(): int
    {
        [$where, $params] = $this->unscopedWhere([], []);

        return $this->countWhere($where, $params);
    }
}
