<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Loyalty;

use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Database\Repository\AbstractRepository;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Loyalty\Exception\LoyaltyAccountNotFoundException;
use AutoWashManager\Domain\Loyalty\Exception\LoyaltyAccountPersistenceException;
use AutoWashManager\Domain\Loyalty\LoyaltyAccount;
use AutoWashManager\Domain\Loyalty\LoyaltyAccountId;
use AutoWashManager\Domain\Loyalty\LoyaltyAccountRepositoryInterface;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use wpdb;

/**
 * wpdb-backed loyalty account repository. Branch-scoped, following the WashBay
 * pattern.
 *
 * A SINGLE-ROW AGGREGATE, SO NO TRANSACTION HERE. Write boundaries are opened by
 * the application service so recorded events are released only after the commit
 * (ADR-010).
 *
 * ORDERING IS DETERMINISTIC. The members list sorts by `points DESC` with `id`
 * breaking ties, so a page of equal-balance accounts cannot shuffle between
 * requests and drop or repeat rows.
 *
 * findByCustomer() answers the one-account-per-customer question the service asks
 * before opening an account. It does not own the rule; refusing a second account
 * is the service's decision.
 *
 * NO delete() (ADR-018).
 *
 * @extends AbstractRepository<LoyaltyAccount>
 */
final class WpdbLoyaltyAccountRepository extends AbstractRepository implements LoyaltyAccountRepositoryInterface
{
    private const ORDER_BY = '`points` DESC, `id` ASC';

    public function __construct(
        wpdb $wpdb,
        LoggerInterface $logger,
        private readonly LoyaltyAccountMapper $mapper,
        private readonly EventDispatcherInterface $events,
    ) {
        parent::__construct($wpdb, $logger);
    }

    protected function table(): string
    {
        return Tables::loyaltyAccounts();
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function hydrate(array $row): LoyaltyAccount
    {
        return $this->mapper->toEntity($row);
    }

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    public function save(LoyaltyAccount $account): void
    {
        $account->isPersisted() ? $this->update($account) : $this->insert($account);

        foreach ($account->releaseEvents() as $event) {
            $this->events->dispatch($event);
        }
    }

    /**
     * @throws LoyaltyAccountPersistenceException
     */
    private function insert(LoyaltyAccount $account): void
    {
        $id = $this->insertRow($this->mapper->toRow($account), $this->mapper->rowFormats());

        if (null === $id) {
            throw LoyaltyAccountPersistenceException::writeFailed('insert', $this->wpdb->last_error);
        }

        $account->assignId(LoyaltyAccountId::fromInt($id));

        $this->logger->info(
            'Loyalty account opened.',
            [
                'loyalty_account_id' => $id,
                'branch_id'          => $account->branchId()->toInt(),
            ]
        );
    }

    /**
     * @throws LoyaltyAccountPersistenceException
     */
    private function update(LoyaltyAccount $account): void
    {
        $id = $account->requireId();

        $updated = $this->updateById(
            $id->toInt(),
            $this->mapper->toUpdateRow($account),
            $this->mapper->updateFormats()
        );

        if (!$updated) {
            throw LoyaltyAccountPersistenceException::writeFailed('update', $this->wpdb->last_error);
        }

        $this->logger->info('Loyalty account updated.', ['loyalty_account_id' => $id->toInt()]);
    }

    // -----------------------------------------------------------------------
    // Reading — surrogate key (unscoped)
    // -----------------------------------------------------------------------

    public function get(LoyaltyAccountId $id): LoyaltyAccount
    {
        $account = $this->find($id);

        if (null === $account) {
            throw LoyaltyAccountNotFoundException::withId($id);
        }

        return $account;
    }

    public function find(LoyaltyAccountId $id): ?LoyaltyAccount
    {
        [$where, $params] = $this->unscopedWhere(['`id` = %d'], [$id->toInt()]);

        return $this->fetchEntity($where, $params);
    }

    // -----------------------------------------------------------------------
    // Reading — branch-scoped
    // -----------------------------------------------------------------------

    public function findByCustomer(BranchId $branchId, CustomerId $customerId): ?LoyaltyAccount
    {
        [$where, $params] = $this->scopedWhere(
            ['`customer_id` = %d'],
            [$customerId->toInt()],
            $branchId
        );

        return $this->fetchEntity($where, $params);
    }

    /**
     * @return PaginatedResult<LoyaltyAccount>
     */
    public function findAll(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        [$where, $params] = $this->scopedWhere([], [], $branchId);

        $page = $this->fetchPage($where, $params, self::ORDER_BY, $pagination);

        return PaginatedResult::of($page['items'], $page['total'], $pagination);
    }
}
