<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Coupon;

use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Coupon\Coupon;
use AutoWashManager\Domain\Coupon\CouponId;
use AutoWashManager\Domain\Coupon\CouponRepositoryInterface;
use AutoWashManager\Domain\Coupon\CouponStatus;
use AutoWashManager\Domain\Coupon\Exception\CouponNotFoundException;
use AutoWashManager\Domain\Coupon\Exception\CouponPersistenceException;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use wpdb;

/**
 * wpdb-backed coupon repository. Branch-scoped, following the WashBay pattern.
 *
 * A SINGLE-ROW AGGREGATE, SO NO TRANSACTION HERE; write boundaries are opened by
 * the application service (ADR-010).
 *
 * ORDERING IS DETERMINISTIC. The admin list sorts newest first by `id DESC`, a
 * stable surrogate order that never shuffles between requests.
 *
 * The code lookups match on `code_comparable`, the stored upper-cased form, so a
 * customer typing "summer20" finds SUMMER20. activeCodeExists() additionally
 * constrains to status = active, which is what lets a withdrawn code be reused.
 *
 * NO delete() (ADR-018).
 *
 * @extends AbstractRepository<Coupon>
 */
final class WpdbCouponRepository extends AbstractRepository implements CouponRepositoryInterface
{
    private const ORDER_BY = '`id` DESC';

    public function __construct(
        wpdb $wpdb,
        LoggerInterface $logger,
        private readonly CouponMapper $mapper,
        private readonly EventDispatcherInterface $events,
    ) {
        parent::__construct($wpdb, $logger);
    }

    protected function table(): string
    {
        return Tables::coupons();
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): Coupon
    {
        return $this->mapper->toEntity($row);
    }

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    public function save(Coupon $coupon): void
    {
        $coupon->isPersisted() ? $this->update($coupon) : $this->insert($coupon);

        foreach ($coupon->releaseEvents() as $event) {
            $this->events->dispatch($event);
        }
    }

    /**
     * @throws CouponPersistenceException
     */
    private function insert(Coupon $coupon): void
    {
        $id = $this->insertRow($this->mapper->toRow($coupon), $this->mapper->rowFormats());

        if (null === $id) {
            throw CouponPersistenceException::writeFailed('insert', $this->wpdb->last_error);
        }

        $coupon->assignId(CouponId::fromInt($id));

        $this->logger->info(
            'Coupon created.',
            [
                'coupon_id' => $id,
                'branch_id' => $coupon->branchId()->toInt(),
            ]
        );
    }

    /**
     * @throws CouponPersistenceException
     */
    private function update(Coupon $coupon): void
    {
        $id = $coupon->requireId();

        $updated = $this->updateById(
            $id->toInt(),
            $this->mapper->toUpdateRow($coupon),
            $this->mapper->updateFormats()
        );

        if (!$updated) {
            throw CouponPersistenceException::writeFailed('update', $this->wpdb->last_error);
        }

        $this->logger->info('Coupon updated.', ['coupon_id' => $id->toInt()]);
    }

    // -----------------------------------------------------------------------
    // Reading — surrogate key (unscoped)
    // -----------------------------------------------------------------------

    public function get(CouponId $id): Coupon
    {
        $coupon = $this->find($id);

        if (null === $coupon) {
            throw CouponNotFoundException::withId($id);
        }

        return $coupon;
    }

    public function find(CouponId $id): ?Coupon
    {
        [$where, $params] = $this->unscopedWhere(['`id` = %d'], [$id->toInt()]);

        return $this->fetchEntity($where, $params);
    }

    // -----------------------------------------------------------------------
    // Reading — branch-scoped
    // -----------------------------------------------------------------------

    public function findByCode(BranchId $branchId, string $code): ?Coupon
    {
        [$where, $params] = $this->scopedWhere(
            ['`code_comparable` = %s'],
            [$this->comparable($code)],
            $branchId
        );

        return $this->fetchEntity($where, $params);
    }

    public function activeCodeExists(BranchId $branchId, string $code, ?CouponId $excluding = null): bool
    {
        $conditions = ['`code_comparable` = %s', '`status` = %s'];
        $params     = [$this->comparable($code), CouponStatus::Active->value];

        if (null !== $excluding) {
            $conditions[] = '`id` <> %d';
            $params[]     = $excluding->toInt();
        }

        [$where, $bound] = $this->scopedWhere($conditions, $params, $branchId);

        return $this->existsWhere($where, $bound);
    }

    /**
     * @return PaginatedResult<Coupon>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }

    private function comparable(string $code): string
    {
        return strtoupper(trim(preg_replace('/\s+/u', '', $code) ?? ''));
    }
}
