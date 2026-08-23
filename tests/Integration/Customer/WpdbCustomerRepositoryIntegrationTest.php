<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Customer;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\Event\CustomerCreated;
use AutoWashManager\Domain\Customer\Event\CustomerDeactivated;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Customer\Exception\CustomerPersistenceException;
use AutoWashManager\Domain\Customer\Name\BusinessName;
use AutoWashManager\Domain\Customer\Name\PersonName;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Infrastructure\Persistence\Customer\CustomerMapper;
use AutoWashManager\Infrastructure\Persistence\Customer\WpdbCustomerRepository;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Integration tests for the customer repository against a real SQL engine.
 *
 * This is the REFERENCE repository integration test. Branch scoping is exercised
 * here in production (Customer is its first real consumer), so the scoping cases
 * below are the template every future repository test copies.
 *
 * @covers \AutoWashManager\Infrastructure\Persistence\Customer\WpdbCustomerRepository
 * @covers \AutoWashManager\Database\Repository\AbstractRepository
 */
final class WpdbCustomerRepositoryIntegrationTest extends IntegrationTestCase
{
    private const BRANCH_A = 1;
    private const BRANCH_B = 2;

    private WpdbCustomerRepository $repository;
    private RecordingDispatcher $events;

    protected function setUp(): void
    {
        parent::setUp();

        $this->events     = new RecordingDispatcher();
        $this->repository = new WpdbCustomerRepository(
            $this->wpdb,
            new NullLogger(),
            new CustomerMapper(),
            $this->events,
        );
    }

    // ---------------------------------------------------------------------
    // Persistence and hydration
    // ---------------------------------------------------------------------

    public function testSaveInsertsAndAssignsAnId(): void
    {
        $customer = $this->individual(self::BRANCH_A, 'Layla', 'Al-Rawdah', '0501111111');

        $this->repository->save($customer);

        $this->assertTrue($customer->isPersisted());
        $this->assertGreaterThan(0, $customer->requireId()->toInt());
    }

    public function testAnIndividualRoundTripsThroughStorage(): void
    {
        $customer = $this->individual(self::BRANCH_A, 'Layla', 'Al-Rawdah', '0501111111');
        $customer->changeEmail(EmailAddress::fromString('layla@example.com'));
        $customer->setMarketingConsent(true);
        $this->repository->save($customer);

        $loaded = $this->repository->get($customer->requireId());

        $this->assertInstanceOf(PersonName::class, $loaded->name());
        $this->assertSame('Layla Al-Rawdah', $loaded->name()->displayName());
        $this->assertSame('layla@example.com', $loaded->email()?->value);
        $this->assertTrue($loaded->hasMarketingConsent());
    }

    public function testABusinessCustomerRoundTrips(): void
    {
        $customer = Customer::create(
            BranchId::fromInt(self::BRANCH_A),
            BusinessName::of('Gulf Fleet Services'),
            PhoneNumber::fromInput('0509999999', '966'),
        );
        $this->repository->save($customer);

        $loaded = $this->repository->get($customer->requireId());

        $this->assertInstanceOf(BusinessName::class, $loaded->name());
        $this->assertSame('Gulf Fleet Services', $loaded->name()->displayName());
    }

    public function testTimestampsRoundTripAsUtc(): void
    {
        $created  = new DateTimeImmutable('2026-08-01 09:30:00', new DateTimeZone('UTC'));
        $customer = Customer::create(
            BranchId::fromInt(self::BRANCH_A),
            PersonName::of('A'),
            PhoneNumber::fromInput('0501234567', '966'),
            now: $created,
        );
        $this->repository->save($customer);

        $loaded = $this->repository->get($customer->requireId());

        $this->assertSame('UTC', $loaded->createdAt()->getTimezone()->getName());
        $this->assertSame('2026-08-01 09:30', $loaded->createdAt()->format('Y-m-d H:i'));
    }

    public function testUpdatePersistsWithoutInsertingARow(): void
    {
        $customer = $this->individual(self::BRANCH_A, 'Layla', 'Al-Rawdah', '0501111111');
        $this->repository->save($customer);

        $customer->changeName(PersonName::of('Layla', 'Ahmed'));
        $this->repository->save($customer);

        $this->assertSame(1, $this->repository->countAll(BranchId::fromInt(self::BRANCH_A)));
        $this->assertSame('Layla Ahmed', $this->repository->get($customer->requireId())->name()->displayName());
    }

    // ---------------------------------------------------------------------
    // Phone normalisation and duplicate prevention
    // ---------------------------------------------------------------------

    /**
     * The identity guarantee: differently-formatted spellings of one number are
     * the same customer, so the second insert is rejected as a duplicate.
     */
    public function testDifferentFormattingOfTheSameNumberIsADuplicate(): void
    {
        $this->repository->save($this->individual(self::BRANCH_A, 'Layla', '', '0501234567'));

        $this->expectException(CustomerPersistenceException::class);
        $this->expectExceptionMessageMatches('/unique per branch/');

        // Same number, typed differently.
        $duplicate = Customer::create(
            BranchId::fromInt(self::BRANCH_A),
            PersonName::of('Impostor'),
            PhoneNumber::fromInput('+966 50 123 4567'),
        );
        $this->repository->save($duplicate);
    }

    public function testFindByPhoneNormalisesTheLookup(): void
    {
        $customer = $this->individual(self::BRANCH_A, 'Layla', '', '0501234567');
        $this->repository->save($customer);

        // Looked up with yet another spelling.
        $found = $this->repository->findByPhone(
            BranchId::fromInt(self::BRANCH_A),
            PhoneNumber::fromInput('00966501234567')
        );

        $this->assertNotNull($found);
        $this->assertTrue($found->requireId()->equals($customer->requireId()));
    }

    public function testPhoneExistsIgnoresTheCustomerBeingUpdated(): void
    {
        $customer = $this->individual(self::BRANCH_A, 'Layla', '', '0501234567');
        $this->repository->save($customer);

        $branch = BranchId::fromInt(self::BRANCH_A);
        $phone  = PhoneNumber::fromInput('0501234567', '966');

        $this->assertFalse($this->repository->phoneExists($branch, $phone, $customer->requireId()));
        $this->assertTrue($this->repository->phoneExists($branch, $phone));
    }

    // ---------------------------------------------------------------------
    // BRANCH SCOPING — the headline behaviour, first production use.
    // ---------------------------------------------------------------------

    /**
     * The same phone number at two different branches is two different
     * customers, and neither branch's queries see the other's.
     */
    public function testTheSamePhoneAtTwoBranchesIsTwoCustomers(): void
    {
        $this->repository->save($this->individual(self::BRANCH_A, 'Layla', '', '0501234567'));
        $this->repository->save($this->individual(self::BRANCH_B, 'Different Person', '', '0501234567'));

        $this->assertSame(1, $this->repository->countAll(BranchId::fromInt(self::BRANCH_A)));
        $this->assertSame(1, $this->repository->countAll(BranchId::fromInt(self::BRANCH_B)));
    }

    public function testFindAllReturnsOnlyTheGivenBranchesCustomers(): void
    {
        $this->repository->save($this->individual(self::BRANCH_A, 'A One', '', '0500000001'));
        $this->repository->save($this->individual(self::BRANCH_A, 'A Two', '', '0500000002'));
        $this->repository->save($this->individual(self::BRANCH_B, 'B One', '', '0500000003'));

        $branchA = $this->repository->findAll(BranchId::fromInt(self::BRANCH_A), Pagination::firstPage());
        $branchB = $this->repository->findAll(BranchId::fromInt(self::BRANCH_B), Pagination::firstPage());

        $this->assertSame(2, $branchA->total);
        $this->assertSame(1, $branchB->total);
    }

    public function testFindByPhoneIsBranchScoped(): void
    {
        $this->repository->save($this->individual(self::BRANCH_A, 'Branch A Client', '', '0501234567'));

        // The same number exists at A but not B.
        $atB = $this->repository->findByPhone(
            BranchId::fromInt(self::BRANCH_B),
            PhoneNumber::fromInput('0501234567', '966')
        );

        $this->assertNull($atB, 'Branch B must not see branch A customers.');
    }

    public function testSearchIsBranchScopedAndMatchesNameAndPhone(): void
    {
        $this->repository->save($this->individual(self::BRANCH_A, 'Layla', 'Ahmed', '0501111111'));
        $this->repository->save($this->individual(self::BRANCH_A, 'Omar', 'Khan', '0502222222'));
        $this->repository->save($this->individual(self::BRANCH_B, 'Layla', 'Other', '0503333333'));

        $branch = BranchId::fromInt(self::BRANCH_A);

        $byName = $this->repository->search($branch, 'Layla', Pagination::firstPage());

        // Phones are stored E.164, so phone search matches the stored form.
        // "502222" is a substring of Omar's +966502222222. Searching the local
        // "0502222" form would NOT match — a known limitation recorded as
        // technical debt in docs/modules/customer.md.
        $byPhone = $this->repository->search($branch, '502222', Pagination::firstPage());

        $this->assertSame(1, $byName->total, 'Search must not cross branches.');
        $this->assertSame(1, $byPhone->total);
    }

    public function testFindActiveExcludesInactiveWithinTheBranch(): void
    {
        $this->repository->save($this->individual(self::BRANCH_A, 'Active', '', '0500000001'));

        $inactive = $this->individual(self::BRANCH_A, 'Inactive', '', '0500000002');
        $this->repository->save($inactive);
        $inactive->deactivate();
        $this->repository->save($inactive);

        $branch = BranchId::fromInt(self::BRANCH_A);
        $this->assertSame(1, $this->repository->countActive($branch));
        $this->assertSame(2, $this->repository->countAll($branch));
    }

    // ---------------------------------------------------------------------
    // New customers in a range (the dashboard's "new customers" figure)
    // ---------------------------------------------------------------------

    public function testCountCreatedBetweenCountsOnlyThatBranchAndRange(): void
    {
        // Two created inside August, one before it, one at another branch.
        $this->saveWithCreatedAt(self::BRANCH_A, 'In One', '0500000001', '2026-08-10 09:00:00');
        $this->saveWithCreatedAt(self::BRANCH_A, 'In Two', '0500000002', '2026-08-20 18:00:00');
        $this->saveWithCreatedAt(self::BRANCH_A, 'Before', '0500000003', '2026-07-31 23:59:59');
        $this->saveWithCreatedAt(self::BRANCH_B, 'Other', '0500000004', '2026-08-15 12:00:00');

        $count = $this->repository->countCreatedBetween(BranchId::fromInt(self::BRANCH_A), $this->august());
        $this->assertSame(2, $count);
    }

    public function testCountCreatedBetweenRangeIsHalfOpen(): void
    {
        // Exactly at the start is included; exactly at the end is excluded.
        $this->saveWithCreatedAt(self::BRANCH_A, 'At Start', '0500000001', '2026-08-01 00:00:00');
        $this->saveWithCreatedAt(self::BRANCH_A, 'At End', '0500000002', '2026-09-01 00:00:00');

        $count = $this->repository->countCreatedBetween(BranchId::fromInt(self::BRANCH_A), $this->august());
        $this->assertSame(1, $count);
    }

    // ---------------------------------------------------------------------
    // Surrogate-key lookups (unscoped — the id is globally unique)
    // ---------------------------------------------------------------------

    public function testFindByIdReturnsNullAndGetThrowsWhenMissing(): void
    {
        $this->assertNull($this->repository->find(CustomerId::fromInt(999)));

        $this->expectException(CustomerNotFoundException::class);
        $this->repository->get(CustomerId::fromInt(999));
    }

    // ---------------------------------------------------------------------
    // Domain events after commit
    // ---------------------------------------------------------------------

    public function testSaveDispatchesCreatedEventWithGeneratedId(): void
    {
        $customer = $this->individual(self::BRANCH_A, 'Layla', '', '0501234567');

        $this->repository->save($customer);

        $created = $this->events->dispatched[0];
        $this->assertInstanceOf(CustomerCreated::class, $created);
        $this->assertSame($customer->requireId()->toInt(), $created->customerId);
    }

    public function testUpdateDispatchesDeactivatedEvent(): void
    {
        $customer = $this->individual(self::BRANCH_A, 'Layla', '', '0501234567');
        $this->repository->save($customer);
        $this->events->dispatched = [];

        $customer->deactivate();
        $this->repository->save($customer);

        $this->assertSame([CustomerDeactivated::class], $this->events->dispatchedClasses());
    }

    private function individual(int $branch, string $first, string $last, string $phone): Customer
    {
        return Customer::create(
            BranchId::fromInt($branch),
            PersonName::of($first, $last),
            PhoneNumber::fromInput($phone, '966'),
        );
    }

    private function saveWithCreatedAt(int $branch, string $first, string $phone, string $createdAtUtc): void
    {
        $this->repository->save(Customer::create(
            BranchId::fromInt($branch),
            PersonName::of($first),
            PhoneNumber::fromInput($phone, '966'),
            now: new DateTimeImmutable($createdAtUtc, new DateTimeZone('UTC')),
        ));
    }

    private function august(): DateRange
    {
        return DateRange::between(
            new DateTimeImmutable('2026-08-01 00:00:00', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-09-01 00:00:00', new DateTimeZone('UTC'))
        );
    }
}
