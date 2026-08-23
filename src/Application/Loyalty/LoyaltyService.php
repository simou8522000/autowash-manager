<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Loyalty;

use AutoWashManager\Application\Loyalty\Command\EarnPoints;
use AutoWashManager\Application\Loyalty\Command\OpenLoyaltyAccount;
use AutoWashManager\Application\Loyalty\Command\RedeemPoints;
use AutoWashManager\Application\Loyalty\Exception\LoyaltyValidationException;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Loyalty\Exception\LoyaltyAccountNotFoundException;
use AutoWashManager\Domain\Loyalty\LoyaltyAccount;
use AutoWashManager\Domain\Loyalty\LoyaltyAccountId;
use AutoWashManager\Domain\Loyalty\LoyaltyAccountRepositoryInterface;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Application service for a branch's loyalty accounts.
 *
 * ORCHESTRATION ONLY, mirroring WashBayService. The balance invariant (positive
 * amounts, no overdraft) stays in the aggregate. This service adds only the rules
 * that need something the aggregate cannot see:
 *
 * 1. THE BRANCH must exist and be active before an account is opened.
 * 2. ONE ACCOUNT PER CUSTOMER — checked through findByCustomer before opening,
 *    producing a clear domain error rather than a database write failure.
 *
 * Every write runs inside transactional(), so recorded events are released only
 * after the commit (ADR-010). Depends only on Domain and Core contracts.
 */
final class LoyaltyService
{
    public function __construct(
        private readonly LoyaltyAccountRepositoryInterface $accounts,
        private readonly BranchRepositoryInterface $branches,
        private readonly TransactionInterface $transactions,
    ) {
    }

    /**
     * Opens a loyalty account for a customer.
     *
     * @throws BranchNotFoundException     When the branch does not exist.
     * @throws LoyaltyValidationException  When the branch is inactive or the
     *                                     customer already has an account.
     */
    public function open(OpenLoyaltyAccount $command): LoyaltyAccountId
    {
        $this->assertBranchAcceptsLoyalty($command->branchId);
        $this->assertNoExistingAccount($command->branchId, $command->customerId);

        $account = LoyaltyAccount::open($command->branchId, $command->customerId);

        $this->transactions->transactional(function () use ($account): void {
            $this->accounts->save($account);
        });

        return $account->requireId();
    }

    /**
     * Credits points to an account.
     *
     * @throws LoyaltyAccountNotFoundException
     * @throws InvalidValueException When the amount is not positive.
     */
    public function earn(EarnPoints $command): void
    {
        $account = $this->accounts->get($command->accountId);

        $account->earn($command->points);

        $this->transactions->transactional(function () use ($account): void {
            $this->accounts->save($account);
        });
    }

    /**
     * Redeems points from an account.
     *
     * @throws LoyaltyAccountNotFoundException
     * @throws InvalidValueException When the amount is not positive or exceeds the
     *                               balance.
     */
    public function redeem(RedeemPoints $command): void
    {
        $account = $this->accounts->get($command->accountId);

        $account->redeem($command->points);

        $this->transactions->transactional(function () use ($account): void {
            $this->accounts->save($account);
        });
    }

    /**
     * A branch's loyalty members, highest balance first.
     *
     * @return PaginatedResult<LoyaltyAccount>
     */
    public function members(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        return $this->accounts->findAll($branchId, $pagination);
    }

    /**
     * @throws LoyaltyAccountNotFoundException
     */
    public function get(LoyaltyAccountId $id): LoyaltyAccount
    {
        return $this->accounts->get($id);
    }

    private function assertBranchAcceptsLoyalty(BranchId $branchId): void
    {
        if (!$this->branches->get($branchId)->isActive()) {
            throw LoyaltyValidationException::branchInactive($branchId);
        }
    }

    private function assertNoExistingAccount(BranchId $branchId, CustomerId $customerId): void
    {
        if (null !== $this->accounts->findByCustomer($branchId, $customerId)) {
            throw LoyaltyValidationException::accountAlreadyExists($branchId, $customerId);
        }
    }
}
