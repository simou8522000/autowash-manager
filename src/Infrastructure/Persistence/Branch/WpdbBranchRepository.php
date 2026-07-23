<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Branch;

use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\BranchStatus;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Branch\Exception\BranchPersistenceException;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PaginatedResult;
use wpdb;

/**
 * wpdb-backed branch repository.
 *
 * The reference implementation every later repository follows.
 *
 * EVENT RELEASE IS THE IMPORTANT PART. The entity records events as it changes
 * but never dispatches them — it cannot know whether its transaction committed.
 * This class releases them only after the write succeeds. Combined with the
 * DeferringEventDispatcher (which buffers while a transaction is open), that
 * upholds ADR-010 end to end: no BranchCreated reaches a listener for a branch
 * that was rolled back.
 *
 * BRANCH SCOPING DOES NOT APPLY HERE. `branchColumn()` returns null because a
 * branch is not scoped to a branch. It is the one table in the project where
 * that is true, and stating it explicitly is what stops the base class from
 * quietly adding a nonsensical `branch_id = ?` condition.
 *
 * @extends AbstractRepository<Branch>
 */
final class WpdbBranchRepository extends AbstractRepository implements BranchRepositoryInterface
{
    public function __construct(
        wpdb $wpdb,
        LoggerInterface $logger,
        private readonly BranchMapper $mapper,
        private readonly EventDispatcherInterface $events,
    ) {
        parent::__construct($wpdb, $logger);
    }

    protected function table(): string
    {
        return Tables::branches();
    }

    /**
     * A branch has no parent branch.
     */
    protected function branchColumn(): ?string
    {
        return null;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): Branch
    {
        return $this->mapper->toEntity($row);
    }

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    public function save(Branch $branch): void
    {
        $branch->isPersisted() ? $this->update($branch) : $this->insert($branch);

        // Only now, after a confirmed write, does the world hear about it.
        foreach ($branch->releaseEvents() as $event) {
            $this->events->dispatch($event);
        }
    }

    /**
     * @throws BranchPersistenceException
     */
    private function insert(Branch $branch): void
    {
        $this->assertSlugAvailable($branch->slug(), null);

        $id = $this->insertRow($this->mapper->toRow($branch), $this->mapper->rowFormats());

        if (null === $id) {
            throw BranchPersistenceException::writeFailed('insert', $this->wpdb->last_error);
        }

        // Assigning the identifier also backfills it into the pending
        // BranchCreated event, which was recorded before one existed.
        $branch->assignId(BranchId::fromInt($id));

        $this->logger->info('Branch created.', ['branch_id' => $id, 'slug' => $branch->slug()->value]);
    }

    /**
     * @throws BranchPersistenceException
     */
    private function update(Branch $branch): void
    {
        $id = $branch->requireId();

        $this->assertSlugAvailable($branch->slug(), $id);

        $updated = $this->updateById(
            $id->toInt(),
            $this->mapper->toUpdateRow($branch),
            $this->mapper->updateFormats()
        );

        if (!$updated) {
            throw BranchPersistenceException::writeFailed('update', $this->wpdb->last_error);
        }

        $this->logger->info('Branch updated.', ['branch_id' => $id->toInt()]);
    }

    /**
     * Checks uniqueness before writing.
     *
     * The UNIQUE index is the real guarantee; this exists to turn a raw
     * database error into a domain exception carrying a message an operator can
     * act on. The index still protects against the race between this check and
     * the write.
     *
     * @throws BranchPersistenceException
     */
    private function assertSlugAvailable(Slug $slug, ?BranchId $excluding): void
    {
        if ($this->slugExists($slug, $excluding)) {
            throw BranchPersistenceException::duplicateSlug($slug);
        }
    }

    // -----------------------------------------------------------------------
    // Reading
    // -----------------------------------------------------------------------

    public function get(BranchId $id): Branch
    {
        $branch = $this->find($id);

        if (null === $branch) {
            throw BranchNotFoundException::withId($id);
        }

        return $branch;
    }

    public function find(BranchId $id): ?Branch
    {
        [$where, $params] = $this->unscopedWhere(['`id` = %d'], [$id->toInt()]);

        return $this->fetchEntity($where, $params);
    }

    public function findBySlug(Slug $slug): ?Branch
    {
        [$where, $params] = $this->unscopedWhere(['`slug` = %s'], [$slug->value]);

        return $this->fetchEntity($where, $params);
    }

    public function findDefault(): ?Branch
    {
        [$where, $params] = $this->unscopedWhere(['`is_default` = %d'], [1]);

        return $this->fetchEntity($where, $params);
    }

    /**
     * @return PaginatedResult<Branch>
     */
    public function findAll(Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->unscopedWhere([], []);

        $page = $this->fetchPage($where, $params, '`name` ASC, `id` ASC', $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    /**
     * @return PaginatedResult<Branch>
     */
    public function findActive(Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->unscopedWhere(
            ['`status` = %s'],
            [BranchStatus::Active->value]
        );

        $page = $this->fetchPage($where, $params, '`name` ASC, `id` ASC', $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    public function slugExists(Slug $slug, ?BranchId $excluding = null): bool
    {
        $conditions = ['`slug` = %s'];
        $params     = [$slug->value];

        if (null !== $excluding) {
            $conditions[] = '`id` <> %d';
            $params[]     = $excluding->toInt();
        }

        [$where, $bound] = $this->unscopedWhere($conditions, $params);

        return $this->existsWhere($where, $bound);
    }

    public function countAll(): int
    {
        [$where, $params] = $this->unscopedWhere([], []);

        return $this->countWhere($where, $params);
    }

    public function countActive(): int
    {
        [$where, $params] = $this->unscopedWhere(
            ['`status` = %s'],
            [BranchStatus::Active->value]
        );

        return $this->countWhere($where, $params);
    }
}
