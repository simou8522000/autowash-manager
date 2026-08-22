<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Customer;

use AutoWashManager\Application\Customer\Command\ActivateCustomer;
use AutoWashManager\Application\Customer\Command\ChangeCustomerPhone;
use AutoWashManager\Application\Customer\Command\CreateCustomer;
use AutoWashManager\Application\Customer\Command\DeactivateCustomer;
use AutoWashManager\Application\Customer\Command\SetMarketingConsent;
use AutoWashManager\Application\Customer\Command\UpdateCustomerDetails;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Application\Customer\Exception\CustomerValidationException;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerType;
use AutoWashManager\Domain\Customer\Event\CustomerActivated;
use AutoWashManager\Domain\Customer\Event\CustomerCreated;
use AutoWashManager\Domain\Customer\Event\CustomerDeactivated;
use AutoWashManager\Domain\Customer\Event\CustomerUpdated;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Customer\Name\BusinessName;
use AutoWashManager\Domain\Customer\Name\CustomerName;
use AutoWashManager\Domain\Customer\Name\PersonName;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Shared\Timezone;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeBranchRepository;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use AutoWashManager\Tests\Unit\Application\Customer\Support\FakeCustomerRepository;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The application service's own responsibilities: the branch rule, per-branch
 * phone uniqueness, and transaction boundaries.
 *
 * Aggregate-internal rules are NOT re-tested here — they belong to the Domain
 * suite. What is asserted is that the service delegates to the aggregate and
 * neither duplicates nor bypasses it.
 *
 * The uniqueness assertions carry most of the weight. The phone is the
 * customer's business identity, it is the one rule this service owns, and it is
 * the one place where being quietly wrong means a returning customer is
 * registered twice.
 *
 * @covers \AutoWashManager\Application\Customer\CustomerService
 * @covers \AutoWashManager\Application\Customer\Exception\CustomerValidationException
 */
final class CustomerServiceTest extends TestCase
{
    private const BRANCH = 1;
    private const OTHER_BRANCH = 2;

    private CustomerService $service;
    private FakeCustomerRepository $customers;
    private FakeBranchRepository $branches;
    private FakeTransaction $transaction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transaction = new FakeTransaction();
        $this->customers   = new FakeCustomerRepository($this->transaction);
        $this->branches    = new FakeBranchRepository();

        $this->branches->add($this->branch(self::BRANCH));

        $this->service = new CustomerService(
            $this->customers,
            $this->branches,
            $this->transaction,
        );
    }

    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    public function testCreateReturnsTheAssignedIdentifier(): void
    {
        $this->assertSame(1, $this->service->create($this->createCommand())->toInt());
    }

    public function testCreatePersistsAnActiveCustomer(): void
    {
        $id       = $this->service->create($this->createCommand());
        $customer = $this->customers->get($id);

        $this->assertSame('Mohammed Ali', $customer->name()->displayName());
        $this->assertSame(self::BRANCH, $customer->branchId()->toInt());
        $this->assertTrue($customer->isActive());
    }

    public function testABusinessCustomerKeepsItsType(): void
    {
        // The type is read off the name rather than carried separately, so an
        // Individual can never end up holding a company name.
        $id = $this->service->create($this->createCommand(name: BusinessName::of('Al-Salam Logistics')));

        $this->assertSame(CustomerType::Business, $this->customers->get($id)->type());
    }

    public function testCreateIsRefusedForABranchThatDoesNotExist(): void
    {
        $this->expectException(BranchNotFoundException::class);

        $this->service->create($this->createCommand(branchId: 99));
    }

    public function testCreateIsRefusedForAnInactiveBranch(): void
    {
        $this->deactivateBranch(self::BRANCH);

        $this->expectException(CustomerValidationException::class);

        $this->service->create($this->createCommand());
    }

    public function testNothingIsWrittenWhenTheBranchIsRefused(): void
    {
        $this->deactivateBranch(self::BRANCH);

        try {
            $this->service->create($this->createCommand());
        } catch (CustomerValidationException) {
            // expected
        }

        $this->assertSame(0, $this->customers->saveCount);
        $this->assertSame(0, $this->transaction->started);
    }

    // ---------------------------------------------------------------------
    // Phone uniqueness
    // ---------------------------------------------------------------------

    public function testASecondCustomerCannotTakeAnExistingNumber(): void
    {
        $this->service->create($this->createCommand());

        $this->expectException(CustomerValidationException::class);

        $this->service->create($this->createCommand(name: PersonName::of('Someone', 'Else')));
    }

    public function testTheDuplicateIsRefusedBeforeAnythingIsWritten(): void
    {
        $this->service->create($this->createCommand());

        $savesBefore = $this->customers->saveCount;

        try {
            $this->service->create($this->createCommand(name: PersonName::of('Someone', 'Else')));
        } catch (CustomerValidationException) {
            // expected
        }

        $this->assertSame($savesBefore, $this->customers->saveCount);
    }

    public function testTheSameNumberMayBeUsedAtAnotherBranch(): void
    {
        // The rule is per-branch: the phone identifies a customer at their
        // location, not globally. The same person may be a client of two.
        $this->branches->add($this->branch(self::OTHER_BRANCH));

        $this->service->create($this->createCommand());
        $id = $this->service->create($this->createCommand(branchId: self::OTHER_BRANCH));

        $this->assertSame(self::OTHER_BRANCH, $this->customers->get($id)->branchId()->toInt());
    }

    public function testAnInactiveCustomerStillHoldsTheirNumber(): void
    {
        // Deactivation is not release. Unlike a retired service, whose name
        // becomes available, a former customer keeps their number so their
        // record can be found and reinstated.
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateCustomer($id));

        $this->expectException(CustomerValidationException::class);

        $this->service->create($this->createCommand(name: PersonName::of('Someone', 'Else')));
    }

    // ---------------------------------------------------------------------
    // Change phone
    // ---------------------------------------------------------------------

    public function testAPhoneNumberCanBeChanged(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->service->changePhone(new ChangeCustomerPhone($id, $this->phone('+966500000999')));

        $this->assertSame('+966500000999', $this->customers->get($id)->phone()->e164);
    }

    public function testAPhoneChangeCannotTakeAnotherCustomersNumber(): void
    {
        $first  = $this->service->create($this->createCommand());
        $second = $this->service->create(
            $this->createCommand(name: PersonName::of('Sara', 'Ahmed'), phone: '+966500000999')
        );

        $this->expectException(CustomerValidationException::class);

        $this->service->changePhone(new ChangeCustomerPhone($second, $this->customers->get($first)->phone()));
    }

    public function testResubmittingTheSameNumberIsNotAConflictWithItself(): void
    {
        // The check excludes the customer being changed, so a no-op submission
        // must not be refused on the grounds that they already hold it.
        $id = $this->service->create($this->createCommand());

        $this->service->changePhone(new ChangeCustomerPhone($id, $this->phone()));

        $this->assertSame('+966500000123', $this->customers->get($id)->phone()->e164);
    }

    public function testAnUnchangedNumberIsNotWritten(): void
    {
        $id = $this->service->create($this->createCommand());

        $savesBefore = $this->customers->saveCount;

        $this->service->changePhone(new ChangeCustomerPhone($id, $this->phone()));

        $this->assertSame($savesBefore, $this->customers->saveCount);
    }

    public function testTheUniquenessCheckUsesTheCustomersOwnBranch(): void
    {
        // The branch is read from the loaded aggregate, never from the caller,
        // so a request cannot nominate which branch it is checked against.
        $this->branches->add($this->branch(self::OTHER_BRANCH));

        $here      = $this->service->create($this->createCommand());
        $elsewhere = $this->service->create(
            $this->createCommand(branchId: self::OTHER_BRANCH, phone: '+966500000999')
        );

        // Taking the other branch's number must be allowed: it is not taken here.
        $this->service->changePhone(new ChangeCustomerPhone($here, $this->customers->get($elsewhere)->phone()));

        $this->assertSame('+966500000999', $this->customers->get($here)->phone()->e164);
    }

    public function testChangingThePhoneOfAMissingCustomerIsRefused(): void
    {
        $this->expectException(CustomerNotFoundException::class);

        $this->service->changePhone(new ChangeCustomerPhone(CustomerId::fromInt(404), $this->phone()));
    }

    // ---------------------------------------------------------------------
    // Update details
    // ---------------------------------------------------------------------

    public function testDetailsAreUpdated(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->service->updateDetails(new UpdateCustomerDetails(
            customerId: $id,
            name: PersonName::of('Mohammed', 'Al-Harbi'),
            email: EmailAddress::fromString('m@example.com'),
            notes: 'Prefers the early slot.',
            preferredLanguage: 'AR',
        ));

        $customer = $this->customers->get($id);

        $this->assertSame('Mohammed Al-Harbi', $customer->name()->displayName());
        $this->assertSame('m@example.com', $customer->email()?->value);
        $this->assertSame('Prefers the early slot.', $customer->notes());
        // Normalisation is the aggregate's business, not this service's.
        $this->assertSame('ar', $customer->preferredLanguage());
    }

    public function testAnIndividualCanBecomeABusiness(): void
    {
        // A customer who registers a company changes type by being given a
        // different kind of name — the reason the name is one polymorphic value.
        $id = $this->service->create($this->createCommand());

        $this->service->updateDetails(new UpdateCustomerDetails(
            customerId: $id,
            name: BusinessName::of('Al-Salam Logistics'),
        ));

        $this->assertSame(CustomerType::Business, $this->customers->get($id)->type());
    }

    public function testDetailsAreNotSubjectToAUniquenessRule(): void
    {
        // Two customers may share a name; only the number identifies them.
        $this->service->create($this->createCommand());
        $second = $this->service->create($this->createCommand(phone: '+966500000999'));

        $this->service->updateDetails(new UpdateCustomerDetails(
            customerId: $second,
            name: PersonName::of('Mohammed', 'Ali'),
        ));

        $this->assertSame('Mohammed Ali', $this->customers->get($second)->name()->displayName());
    }

    public function testAnUnchangedDetailEditIsNotWritten(): void
    {
        $id = $this->service->create($this->createCommand());

        $savesBefore = $this->customers->saveCount;

        $this->service->updateDetails(new UpdateCustomerDetails(
            customerId: $id,
            name: PersonName::of('Mohammed', 'Ali'),
        ));

        $this->assertSame($savesBefore, $this->customers->saveCount);
    }

    public function testAMultiFieldEditProducesOneUpdateEvent(): void
    {
        // The aggregate coalesces consecutive changes, so one save must not
        // announce four separate updates.
        $id = $this->service->create($this->createCommand());

        $this->customers->released = [];

        $this->service->updateDetails(new UpdateCustomerDetails(
            customerId: $id,
            name: PersonName::of('Mohammed', 'Al-Harbi'),
            email: EmailAddress::fromString('m@example.com'),
            notes: 'A note.',
            preferredLanguage: 'ar',
        ));

        $this->assertSame([CustomerUpdated::class], $this->customers->releasedClasses());
    }

    // ---------------------------------------------------------------------
    // Marketing consent
    // ---------------------------------------------------------------------

    public function testConsentIsRecorded(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->service->setMarketingConsent(new SetMarketingConsent($id, true));

        $this->assertTrue($this->customers->get($id)->hasMarketingConsent());
    }

    public function testConsentCanBeWithdrawn(): void
    {
        $id = $this->service->create($this->createCommand(marketingConsent: true));

        $this->service->setMarketingConsent(new SetMarketingConsent($id, false));

        $this->assertFalse($this->customers->get($id)->hasMarketingConsent());
    }

    public function testAnUnchangedConsentDecisionIsNotWritten(): void
    {
        $id = $this->service->create($this->createCommand());

        $savesBefore = $this->customers->saveCount;

        $this->service->setMarketingConsent(new SetMarketingConsent($id, false));

        $this->assertSame($savesBefore, $this->customers->saveCount);
    }

    // ---------------------------------------------------------------------
    // Status
    // ---------------------------------------------------------------------

    public function testACustomerCanBeDeactivated(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->service->deactivate(new DeactivateCustomer($id));

        $this->assertFalse($this->customers->get($id)->isActive());
    }

    public function testADeactivatedCustomerCanBeReinstated(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateCustomer($id));

        $this->service->activate(new ActivateCustomer($id));

        $this->assertTrue($this->customers->get($id)->isActive());
    }

    public function testReinstatementIsNeverRefused(): void
    {
        // Unlike a retired service, whose name may have been taken meanwhile, an
        // inactive customer never released their number, so there is nothing to
        // re-check and nothing that can refuse.
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateCustomer($id));

        $this->service->activate(new ActivateCustomer($id));

        $this->assertContains(CustomerActivated::class, $this->customers->releasedClasses());
    }

    public function testActivatingAnAlreadyActiveCustomerWritesNothing(): void
    {
        $id = $this->service->create($this->createCommand());

        $savesBefore = $this->customers->saveCount;

        $this->service->activate(new ActivateCustomer($id));

        $this->assertSame($savesBefore, $this->customers->saveCount);
    }

    public function testDeactivationIsNotGuardedByWhatTheCustomerOwns(): void
    {
        // The Domain states no rule against removing a customer with vehicles or
        // bookings, and the service must not invent one. Asserted structurally:
        // the service holds no vehicle or booking collaborator to ask.
        $id = $this->service->create($this->createCommand());

        $this->service->deactivate(new DeactivateCustomer($id));

        $this->assertFalse($this->customers->get($id)->isActive());
        $this->assertSame(3, (new \ReflectionClass(CustomerService::class))
            ->getConstructor()?->getNumberOfParameters());
    }

    // ---------------------------------------------------------------------
    // Absent by design
    // ---------------------------------------------------------------------

    public function testTheServiceOffersNoDeletionAndNoReorder(): void
    {
        // Removal is deactivate() and erasure is a separate future anonymisation
        // flow (ADR-018); customers have no display order to arrange.
        foreach (['delete', 'remove', 'erase', 'anonymise', 'anonymize', 'reorder'] as $method) {
            $this->assertFalse(
                method_exists(CustomerService::class, $method),
                sprintf('%s() must not exist on the Customer application service.', $method)
            );
        }
    }

    // ---------------------------------------------------------------------
    // Transactions and events
    // ---------------------------------------------------------------------

    public function testEveryWriteHappensInsideATransaction(): void
    {
        $this->service->create($this->createCommand());

        $this->assertSame([true], $this->customers->activeDuringSave);
        $this->assertSame(1, $this->transaction->committed);
    }

    public function testAFailedWriteRollsBackAndReThrows(): void
    {
        $this->customers->failOnSave = new RuntimeException('database is on fire');

        try {
            $this->service->create($this->createCommand());
            self::fail('The repository failure must propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('database is on fire', $e->getMessage());
        }

        $this->assertSame(1, $this->transaction->started);
        $this->assertSame(0, $this->transaction->committed);
        $this->assertSame(1, $this->transaction->rolledBack);
        $this->assertFalse($this->transaction->active);
    }

    public function testNoEventsEscapeWhenTheWriteFails(): void
    {
        $this->customers->failOnSave = new RuntimeException('nope');

        try {
            $this->service->create($this->createCommand());
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame([], $this->customers->released);
    }

    public function testTheServiceItselfDispatchesNothing(): void
    {
        // No dispatcher is injected: every event reaches the outside world
        // through the repository, after the write (ADR-010).
        $this->service->create($this->createCommand());

        $this->assertSame([CustomerCreated::class], $this->customers->releasedClasses());
    }

    public function testDeactivationAnnouncesItself(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->customers->released = [];

        $this->service->deactivate(new DeactivateCustomer($id));

        $this->assertSame([CustomerDeactivated::class], $this->customers->releasedClasses());
    }

    // ---------------------------------------------------------------------
    // Reading
    // ---------------------------------------------------------------------

    public function testCustomersAreListedForTheBranchThatWasAsked(): void
    {
        $this->branches->add($this->branch(self::OTHER_BRANCH));

        $this->service->create($this->createCommand());
        $this->service->create($this->createCommand(
            branchId: self::OTHER_BRANCH,
            name: PersonName::of('Sara', 'Ahmed'),
            phone: '+966500000999'
        ));

        $listed = $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));

        $this->assertCount(1, $listed->items);
        $this->assertSame('Mohammed Ali', $listed->items[0]->name()->displayName());
    }

    public function testInactiveCustomersAreListedToo(): void
    {
        // Hiding them would leave no route to reinstate one — and a returning
        // customer the counter cannot find gets registered twice.
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateCustomer($id));

        $listed = $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));

        $this->assertCount(1, $listed->items);
        $this->assertFalse($listed->items[0]->isActive());
    }

    public function testSearchMatchesOnName(): void
    {
        $this->service->create($this->createCommand());
        $this->service->create($this->createCommand(
            name: PersonName::of('Sara', 'Ahmed'),
            phone: '+966500000999'
        ));

        $found = $this->service->search(BranchId::fromInt(self::BRANCH), 'sara', Pagination::of(20));

        $this->assertCount(1, $found->items);
        $this->assertSame('Sara Ahmed', $found->items[0]->name()->displayName());
    }

    public function testNewCustomerCountDelegatesToTheBranchScopedRangeCount(): void
    {
        // Two registered inside August, one before it.
        $this->customers->save($this->customerCreatedAt('0500000001', '2026-08-05 10:00:00'));
        $this->customers->save($this->customerCreatedAt('0500000002', '2026-08-25 16:00:00'));
        $this->customers->save($this->customerCreatedAt('0500000003', '2026-07-30 09:00:00'));

        $august = DateRange::between(
            new DateTimeImmutable('2026-08-01 00:00:00', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-09-01 00:00:00', new DateTimeZone('UTC'))
        );

        $this->assertSame(2, $this->service->newCustomerCount(BranchId::fromInt(self::BRANCH), $august));
    }

    private function customerCreatedAt(string $phone, string $createdAtUtc): Customer
    {
        return Customer::create(
            BranchId::fromInt(self::BRANCH),
            PersonName::of('New', 'Customer'),
            PhoneNumber::fromInput($phone, '966'),
            now: new DateTimeImmutable($createdAtUtc, new DateTimeZone('UTC')),
        );
    }

    public function testSearchMatchesOnPhone(): void
    {
        $this->service->create($this->createCommand());
        $this->service->create($this->createCommand(
            name: PersonName::of('Sara', 'Ahmed'),
            phone: '+966500000999'
        ));

        $found = $this->service->search(BranchId::fromInt(self::BRANCH), '000999', Pagination::of(20));

        $this->assertCount(1, $found->items);
        $this->assertSame('Sara Ahmed', $found->items[0]->name()->displayName());
    }

    public function testSearchIsScopedToItsBranch(): void
    {
        // One branch's search must never surface another branch's clients.
        $this->branches->add($this->branch(self::OTHER_BRANCH));

        $this->service->create($this->createCommand(branchId: self::OTHER_BRANCH));

        $found = $this->service->search(BranchId::fromInt(self::BRANCH), 'Mohammed', Pagination::of(20));

        $this->assertCount(0, $found->items);
    }

    public function testGetLoadsASingleCustomer(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->assertSame('Mohammed Ali', $this->service->get($id)->name()->displayName());
    }

    public function testGetRefusesAnIdentifierThatDoesNotExist(): void
    {
        $this->expectException(CustomerNotFoundException::class);

        $this->service->get(CustomerId::fromInt(404));
    }

    public function testReadingOpensNoTransaction(): void
    {
        // A read is not a write boundary; opening one would be a round trip
        // bought for nothing.
        $this->service->create($this->createCommand());

        $before = $this->transaction->started;

        $this->service->list(BranchId::fromInt(self::BRANCH), Pagination::of(20));
        $this->service->search(BranchId::fromInt(self::BRANCH), 'Mohammed', Pagination::of(20));

        $this->assertSame($before, $this->transaction->started);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function phone(string $input = '+966500000123'): PhoneNumber
    {
        return PhoneNumber::fromInput($input);
    }

    private function createCommand(
        int $branchId = self::BRANCH,
        ?CustomerName $name = null,
        string $phone = '+966500000123',
        bool $marketingConsent = false,
    ): CreateCustomer {
        return new CreateCustomer(
            branchId: BranchId::fromInt($branchId),
            name: $name ?? PersonName::of('Mohammed', 'Ali'),
            phone: $this->phone($phone),
            marketingConsent: $marketingConsent,
        );
    }

    private function deactivateBranch(int $id): void
    {
        $branch = $this->branch($id);
        $branch->deactivate();
        $this->branches->add($branch);
    }

    private function branch(int $id): Branch
    {
        $branch = Branch::create(
            slug: Slug::fromString('branch-' . $id),
            name: 'Branch ' . $id,
            timezone: Timezone::fromString('Asia/Riyadh'),
            currency: Currency::fromCode('SAR'),
        );
        $branch->assignId(BranchId::fromInt($id));

        return $branch;
    }
}
