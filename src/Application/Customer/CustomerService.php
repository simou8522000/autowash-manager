<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Customer;

use AutoWashManager\Application\Customer\Command\ActivateCustomer;
use AutoWashManager\Application\Customer\Command\ChangeCustomerPhone;
use AutoWashManager\Application\Customer\Command\CreateCustomer;
use AutoWashManager\Application\Customer\Command\DeactivateCustomer;
use AutoWashManager\Application\Customer\Command\SetMarketingConsent;
use AutoWashManager\Application\Customer\Command\UpdateCustomerDetails;
use AutoWashManager\Application\Customer\Exception\CustomerValidationException;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerRepositoryInterface;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PhoneNumber;

/**
 * Application service for customers.
 *
 * ORCHESTRATION ONLY. Every rule the aggregate can enforce with data it already
 * holds stays in the aggregate: name construction and length, note truncation,
 * language normalisation, the null-safe email comparison, idempotent activation.
 * This service adds exactly the rules that need something the aggregate cannot
 * see.
 *
 * 1. THE BRANCH. A customer references their branch by id and can never load it,
 *    so this service checks the branch exists and is active before anyone is
 *    registered against it.
 *
 * 2. PHONE UNIQUENESS WITHIN A BRANCH. The phone is the customer's business
 *    identity, and "no two customers at a branch share a number" spans rows, so
 *    it lives here — asked through the repository's phoneExists() seam, the same
 *    shape as activeNameExists() in ServiceCatalogService.
 *
 *    UNLIKE Service AND WashBay, THE RULE HAS NO ACTIVE-ONLY QUALIFIER, and the
 *    database enforces it too: customers carry a real UNIQUE(branch_id, phone).
 *    That is not an inconsistency between the modules but a consequence of what
 *    the rules say. "No two ACTIVE services share a name" cannot be expressed as
 *    a constraint and must not block the retire-and-recreate cycle; "no two
 *    customers share a number" is unconditional, so the constraint fits. The
 *    check here exists to turn a violation into a message an operator can act on
 *    BEFORE a write is attempted; the constraint remains the backstop against a
 *    race.
 *
 * 3. TRANSACTION BOUNDARIES. Every write runs inside transactional(), so recorded
 *    events are buffered by the deferring dispatcher and released only after the
 *    commit (ADR-010). The service never dispatches an event itself.
 *
 * NO CLOCK IS INJECTED. No rule here depends on the current time, so the
 * aggregate stamps its own timestamps — the VehicleService pattern.
 *
 * NOTABLY ABSENT: any reorder. Customers have no display order — there is no such
 * field on the aggregate or in the table — because a customer list is read by
 * searching and paging, not by arranging. And any delete: removal is
 * deactivate(), and erasure is a separate future anonymisation flow that must
 * never be reached through this service (ADR-018).
 *
 * ALSO ABSENT: any check on what a customer owns. Deactivating someone with
 * vehicles or outstanding bookings is permitted, because the Domain states no
 * rule against it and inventing one here would put a business decision in the
 * layer least able to justify it.
 *
 * Depends only on Domain contracts and a Core transaction contract; never on
 * Infrastructure or Database.
 */
final class CustomerService
{
    public function __construct(
        private readonly CustomerRepositoryInterface $customers,
        private readonly BranchRepositoryInterface $branches,
        private readonly TransactionInterface $transactions,
    ) {
    }

    /**
     * Registers a customer at a branch.
     *
     * @throws BranchNotFoundException      When the branch does not exist.
     * @throws CustomerValidationException  When the branch is inactive or the
     *                                      number is already on file.
     * @throws InvalidValueException        When the aggregate rejects a field.
     */
    public function create(CreateCustomer $command): CustomerId
    {
        $this->assertBranchAcceptsCustomers($command->branchId);
        $this->assertPhoneIsFree($command->branchId, $command->phone);

        $customer = Customer::create(
            branchId: $command->branchId,
            name: $command->name,
            phone: $command->phone,
            email: $command->email,
            notes: $command->notes,
            marketingConsent: $command->marketingConsent,
            preferredLanguage: $command->preferredLanguage,
        );

        $this->transactions->transactional(function () use ($customer): void {
            $this->customers->save($customer);
        });

        return $customer->requireId();
    }

    /**
     * Corrects a customer's name, email, notes and language preference.
     *
     * No branch lookup is needed: nothing about a detail edit depends on the
     * branch, and the branch cannot change. A closed branch must not block the
     * correction of a misspelled name.
     *
     * No uniqueness check either — none of these fields is an identity. A name
     * is deliberately not unique: two customers called Mohammed Ali is ordinary.
     *
     * @throws CustomerNotFoundException
     * @throws InvalidValueException When the aggregate rejects a field.
     */
    public function updateDetails(UpdateCustomerDetails $command): void
    {
        $customer = $this->customers->get($command->customerId);

        $customer->changeName($command->name);
        $customer->changeEmail($command->email);
        $customer->changeNotes($command->notes);
        $customer->changePreferredLanguage($command->preferredLanguage);

        $this->persistIfChanged($customer);
    }

    /**
     * Changes a customer's phone number.
     *
     * The uniqueness check runs against the branch the customer already belongs
     * to — read from the loaded aggregate, never from the caller, so a request
     * cannot nominate a branch to be checked against.
     *
     * The check excludes this customer, so re-submitting an unchanged number is
     * not a conflict with itself.
     *
     * @throws CustomerNotFoundException
     * @throws CustomerValidationException When another customer holds the number.
     */
    public function changePhone(ChangeCustomerPhone $command): void
    {
        $customer = $this->customers->get($command->customerId);

        $this->assertPhoneIsFree($customer->branchId(), $command->phone, $command->customerId);

        $customer->changePhone($command->phone);

        $this->persistIfChanged($customer);
    }

    /**
     * Records a marketing-consent decision.
     *
     * @throws CustomerNotFoundException
     */
    public function setMarketingConsent(SetMarketingConsent $command): void
    {
        $customer = $this->customers->get($command->customerId);
        $customer->setMarketingConsent($command->granted);

        $this->persistIfChanged($customer);
    }

    /**
     * Returns a customer to the branch's active list.
     *
     * Deliberately no uniqueness re-check, unlike ServiceCatalogService::activate().
     * An inactive customer keeps their number and the database keeps holding it
     * against them, so nothing can have taken it while they were away — the
     * number was never released.
     *
     * @throws CustomerNotFoundException
     */
    public function activate(ActivateCustomer $command): void
    {
        $customer = $this->customers->get($command->customerId);
        $customer->activate();

        $this->persistIfChanged($customer);
    }

    /**
     * Takes a customer off the branch's active list.
     *
     * This is removal, not erasure (ADR-018).
     *
     * @throws CustomerNotFoundException
     */
    public function deactivate(DeactivateCustomer $command): void
    {
        $customer = $this->customers->get($command->customerId);
        $customer->deactivate();

        $this->persistIfChanged($customer);
    }

    // -----------------------------------------------------------------------
    // Reading
    //
    // Thin, and deliberately present. The admin screens need to list, search and
    // load customers, and a controller holding a repository in order to read
    // would also be able to write with it. One collaborator, one direction — the
    // same reasoning as BranchService, ServiceCatalogService, StaffService and
    // WashBayService.
    //
    // THREE METHODS RATHER THAN TWO, because unlike every module before it this
    // one has a screen that searches. findActive(), findByPhone(), countAll() and
    // countActive() stay unexposed: no caller asks them, and an API without a
    // caller is a guess about the future.
    // -----------------------------------------------------------------------

    /**
     * Every customer at a branch, inactive ones included.
     *
     * Inactive customers are shown because hiding them would leave no route to
     * reinstate one — and because a returning customer the counter cannot find is
     * a customer who gets registered twice, which the phone constraint would then
     * refuse.
     *
     * @return PaginatedResult<Customer>
     */
    public function list(BranchId $branchId, Pagination $pagination): PaginatedResult
    {
        return $this->customers->findAll($branchId, $pagination);
    }

    /**
     * Free-text search over name and phone, within one branch.
     *
     * The counter's primary way of finding a returning customer. Scoped like
     * every other collection query, so one branch's search can never surface
     * another branch's clients.
     *
     * @return PaginatedResult<Customer>
     */
    public function search(BranchId $branchId, string $term, Pagination $pagination): PaginatedResult
    {
        return $this->customers->search($branchId, $term, $pagination);
    }

    /**
     * How many customers were first registered at the branch within the range —
     * the dashboard's "new customers" figure. Delegates the branch-scoped count to
     * the repository; the caller supplies the range (typically the branch-local
     * day as a UTC range).
     */
    public function newCustomerCount(BranchId $branchId, DateRange $range): int
    {
        return $this->customers->countCreatedBetween($branchId, $range);
    }

    /**
     * @throws CustomerNotFoundException
     */
    public function get(CustomerId $id): Customer
    {
        return $this->customers->get($id);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Saves inside a transaction, but only when the aggregate actually changed.
     *
     * Every mutator on Customer is a no-op when given its current value,
     * recording no event and leaving updatedAt alone. Writing in that case would
     * burn a round trip to store a byte-identical row, so the absence of a
     * recorded event is taken as proof there is nothing to persist. Same approach
     * as ServiceCatalogService, StaffService and WashBayService.
     */
    private function persistIfChanged(Customer $customer): void
    {
        if (!$customer->hasRecordedEvents()) {
            return;
        }

        $this->transactions->transactional(function () use ($customer): void {
            $this->customers->save($customer);
        });
    }

    /**
     * @throws BranchNotFoundException
     * @throws CustomerValidationException
     */
    private function assertBranchAcceptsCustomers(BranchId $branchId): void
    {
        if (!$this->branches->get($branchId)->isActive()) {
            throw CustomerValidationException::branchInactive($branchId);
        }
    }

    /**
     * The single place this module asks the uniqueness question.
     *
     * The comparison itself belongs to the repository, exactly as it does for
     * Service and WashBay: how two numbers are judged equal is a storage concern,
     * and duplicating that judgement here would give the module two answers that
     * could disagree.
     *
     * @throws CustomerValidationException
     */
    private function assertPhoneIsFree(
        BranchId $branchId,
        PhoneNumber $phone,
        ?CustomerId $excluding = null
    ): void {
        if ($this->customers->phoneExists($branchId, $phone, $excluding)) {
            throw CustomerValidationException::duplicatePhone($branchId, $phone);
        }
    }
}
