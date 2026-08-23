<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Review;

use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Review\Exception\ReviewNotFoundException;
use AutoWashManager\Domain\Review\Exception\ReviewPersistenceException;
use AutoWashManager\Domain\Review\Review;
use AutoWashManager\Domain\Review\ReviewId;
use AutoWashManager\Domain\Review\ReviewRepositoryInterface;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use wpdb;

/**
 * wpdb-backed review repository. Branch-scoped, following the Coupon pattern.
 *
 * A SINGLE-ROW AGGREGATE, SO NO TRANSACTION HERE; write boundaries are opened by
 * the application service (ADR-010). A review is immutable once submitted, so in
 * practice save() only ever inserts, but the update path is kept symmetric with
 * every other repository.
 *
 * ORDERING IS DETERMINISTIC. The admin list sorts newest first by `id DESC`, a
 * stable surrogate order that never shuffles between requests.
 *
 * NO delete() (ADR-018).
 *
 * @extends AbstractRepository<Review>
 */
final class WpdbReviewRepository extends AbstractRepository implements ReviewRepositoryInterface
{
    private const ORDER_BY = '`id` DESC';

    public function __construct(
        wpdb $wpdb,
        LoggerInterface $logger,
        private readonly ReviewMapper $mapper,
        private readonly EventDispatcherInterface $events,
    ) {
        parent::__construct($wpdb, $logger);
    }

    protected function table(): string
    {
        return Tables::reviews();
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): Review
    {
        return $this->mapper->toEntity($row);
    }

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    public function save(Review $review): void
    {
        $review->isPersisted() ? $this->update($review) : $this->insert($review);

        foreach ($review->releaseEvents() as $event) {
            $this->events->dispatch($event);
        }
    }

    /**
     * @throws ReviewPersistenceException
     */
    private function insert(Review $review): void
    {
        $id = $this->insertRow($this->mapper->toRow($review), $this->mapper->rowFormats());

        if (null === $id) {
            throw ReviewPersistenceException::writeFailed('insert', $this->wpdb->last_error);
        }

        $review->assignId(ReviewId::fromInt($id));

        $this->logger->info(
            'Review submitted.',
            [
                'review_id' => $id,
                'branch_id' => $review->branchId()->toInt(),
                'rating'    => $review->rating()->value,
            ]
        );
    }

    /**
     * @throws ReviewPersistenceException
     */
    private function update(Review $review): void
    {
        $id = $review->requireId();

        $updated = $this->updateById(
            $id->toInt(),
            $this->mapper->toUpdateRow($review),
            $this->mapper->updateFormats()
        );

        if (!$updated) {
            throw ReviewPersistenceException::writeFailed('update', $this->wpdb->last_error);
        }

        $this->logger->info('Review updated.', ['review_id' => $id->toInt()]);
    }

    // -----------------------------------------------------------------------
    // Reading — surrogate key (unscoped)
    // -----------------------------------------------------------------------

    public function get(ReviewId $id): Review
    {
        $review = $this->find($id);

        if (null === $review) {
            throw ReviewNotFoundException::withId($id);
        }

        return $review;
    }

    public function find(ReviewId $id): ?Review
    {
        [$where, $params] = $this->unscopedWhere(['`id` = %d'], [$id->toInt()]);

        return $this->fetchEntity($where, $params);
    }

    // -----------------------------------------------------------------------
    // Reading — branch-scoped
    // -----------------------------------------------------------------------

    /**
     * @return PaginatedResult<Review>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    public function branchAverageRating(BranchId $branchId): float
    {
        // AVG over the branch's ratings, read through get_row (not get_var) so the
        // float SQLite returns for AVG comes back inside an array the same way the
        // reporting repository reads its averages. COALESCE makes an empty branch
        // read as 0; the result is rounded to one decimal place in PHP so the
        // contract does not depend on either engine's ROUND semantics.
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        $sql = sprintf('SELECT COALESCE(AVG(`rating`), 0) AS avg FROM %s WHERE %s', $this->quotedTable(), $where);

        /** @var array<string, mixed>|null $row */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $row = $this->wpdb->get_row($this->prepare($sql, $params), ARRAY_A);

        return round((float) ($row['avg'] ?? 0), 1);
    }
}
