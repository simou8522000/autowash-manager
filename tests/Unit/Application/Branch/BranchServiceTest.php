<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Branch;

use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Application\Branch\Command\ActivateBranch;
use AutoWashManager\Application\Branch\Command\CreateBranch;
use AutoWashManager\Application\Branch\Command\DeactivateBranch;
use AutoWashManager\Application\Branch\Command\UpdateBranchDetails;
use AutoWashManager\Application\Branch\Exception\BranchValidationException;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\CurrencyChangeGuardInterface;
use AutoWashManager\Domain\Branch\Event\BranchCreated;
use AutoWashManager\Domain\Branch\Event\BranchDeactivated;
use AutoWashManager\Domain\Branch\Event\BranchUpdated;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Shared\Timezone;
use AutoWashManager\Tests\Unit\Application\Booking\Support\FakeTransaction;
use AutoWashManager\Tests\Unit\Application\Branch\Support\FakeBranchRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The application service's own responsibilities: slug uniqueness, the currency
 * guard seam, and transaction boundaries.
 *
 * Aggregate-internal rules are NOT re-tested here — they belong to the Domain
 * suite. What is asserted is that the service delegates to the aggregate and
 * neither duplicates nor bypasses it.
 *
 * @covers \AutoWashManager\Application\Branch\BranchService
 * @covers \AutoWashManager\Application\Branch\Exception\BranchValidationException
 */
final class BranchServiceTest extends TestCase
{
    private BranchService $service;
    private FakeBranchRepository $branches;
    private FakeTransaction $transaction;
    private bool $currencyChangeAllowed = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transaction = new FakeTransaction();
        $this->branches    = new FakeBranchRepository($this->transaction);

        $guard = new class ($this) implements CurrencyChangeGuardInterface {
            public function __construct(private readonly BranchServiceTest $test)
            {
            }

            public function allowsCurrencyChange(BranchId $branchId): bool
            {
                return $this->test->currencyChangeAllowed();
            }
        };

        $this->service = new BranchService($this->branches, $guard, $this->transaction);
    }

    public function currencyChangeAllowed(): bool
    {
        return $this->currencyChangeAllowed;
    }

    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    public function testCreateReturnsTheAssignedIdentifier(): void
    {
        $this->assertSame(1, $this->service->create($this->createCommand())->toInt());
    }

    public function testCreatePersistsAnActiveBranch(): void
    {
        $id     = $this->service->create($this->createCommand());
        $branch = $this->branches->get($id);

        $this->assertSame('Riyadh Main', $branch->name());
        $this->assertTrue($branch->isActive());
        $this->assertSame('Asia/Riyadh', $branch->timezone()->identifier);
        $this->assertSame('SAR', $branch->currency()->code);
    }

    public function testTheSlugIsDerivedFromTheNameWhenNotSupplied(): void
    {
        // An operator names a location; they do not think about identifiers.
        $id = $this->service->create($this->createCommand());

        $this->assertSame('riyadh-main', $this->branches->get($id)->slug()->value);
    }

    public function testAnExplicitSlugIsHonoured(): void
    {
        // An importer preserving an existing identifier needs this.
        $id = $this->service->create(new CreateBranch(
            name: 'Riyadh Main',
            timezone: Timezone::fromString('Asia/Riyadh'),
            currency: Currency::fromCode('SAR'),
            slug: Slug::fromString('rw-01'),
        ));

        $this->assertSame('rw-01', $this->branches->get($id)->slug()->value);
    }

    public function testADuplicateSlugIsRejected(): void
    {
        $this->service->create($this->createCommand());

        $this->expectException(BranchValidationException::class);
        $this->expectExceptionMessage('already uses the identifier');

        $this->service->create($this->createCommand());
    }

    public function testARejectedCreatePersistsNothing(): void
    {
        $this->service->create($this->createCommand());

        $this->branches->saveCount  = 0;
        $this->transaction->started = 0;
        $this->branches->released   = [];

        try {
            $this->service->create($this->createCommand());
        } catch (BranchValidationException) {
            // expected
        }

        $this->assertSame(0, $this->branches->saveCount);
        $this->assertSame(0, $this->transaction->started);
        $this->assertSame([], $this->branches->released);
    }

    public function testCreateRunsInsideATransactionAndReleasesItsEvent(): void
    {
        $this->service->create($this->createCommand());

        $this->assertSame(1, $this->transaction->started);
        $this->assertSame(1, $this->transaction->committed);
        $this->assertSame([true], $this->branches->activeDuringSave);
        $this->assertSame([BranchCreated::class], $this->branches->releasedClasses());
    }

    public function testFieldValidationIsLeftToTheAggregate(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->service->create($this->createCommand(name: '   '));
    }

    // ---------------------------------------------------------------------
    // Update
    // ---------------------------------------------------------------------

    public function testUpdateAppliesEveryEditableField(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->service->updateDetails(new UpdateBranchDetails(
            branchId: $id,
            name: 'Riyadh Central',
            timezone: Timezone::fromString('Asia/Riyadh'),
            currency: Currency::fromCode('SAR'),
            phone: PhoneNumber::fromInput('+966500000123'),
            email: EmailAddress::fromString('branch@example.com'),
            addressLines: ['King Fahd Road'],
            city: 'Riyadh',
            countryCode: 'sa',
        ));

        $branch = $this->branches->get($id);

        $this->assertSame('Riyadh Central', $branch->name());
        $this->assertSame('+966500000123', $branch->phone()?->e164);
        $this->assertSame('branch@example.com', $branch->email()?->value);
        $this->assertSame(['King Fahd Road'], $branch->addressLines());
        $this->assertSame('SA', $branch->countryCode(), 'The aggregate normalises the country code.');
    }

    public function testUpdateCoalescesIntoOneUpdateEvent(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->branches->released = [];

        $this->service->updateDetails($this->updateCommand($id, name: 'Riyadh Central'));

        $this->assertSame([BranchUpdated::class], $this->branches->releasedClasses());
    }

    public function testAnUnchangedUpdateWritesNothing(): void
    {
        $id    = $this->service->create($this->createCommand());
        $saves = $this->branches->saveCount;

        $this->service->updateDetails($this->updateCommand($id));

        $this->assertSame($saves, $this->branches->saveCount);
        $this->assertSame(1, $this->transaction->started, 'No transaction should open for a no-op.');
    }

    public function testUpdatingAnUnknownBranchIsRejected(): void
    {
        $this->expectException(BranchNotFoundException::class);

        $this->service->updateDetails($this->updateCommand(BranchId::fromInt(404)));
    }

    public function testTheSlugIsNeverCheckedOnUpdate(): void
    {
        // The aggregate has no way to change a slug, so an update cannot create
        // a collision — asking would be a query with no possible consequence.
        $id = $this->service->create($this->createCommand());
        $this->branches->slugChecks = 0;

        $this->service->updateDetails($this->updateCommand($id, name: 'Riyadh Central'));

        $this->assertSame(0, $this->branches->slugChecks);
    }

    // ---------------------------------------------------------------------
    // The currency guard seam
    // ---------------------------------------------------------------------

    public function testTheCurrencyChangeIsRefusedWhenTheGuardSaysNo(): void
    {
        // The aggregate decides; the service only supplies the guard.
        $id = $this->service->create($this->createCommand());

        $this->currencyChangeAllowed = false;

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('financial records');

        $this->service->updateDetails($this->updateCommand($id, currency: 'USD'));
    }

    public function testTheCurrencyChangeIsAllowedWhenTheGuardPermitsIt(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->service->updateDetails($this->updateCommand($id, currency: 'USD'));

        $this->assertSame('USD', $this->branches->get($id)->currency()->code);
    }

    public function testARefusedCurrencyChangePersistsNothing(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->currencyChangeAllowed = false;
        $this->branches->saveCount   = 0;
        $this->transaction->started  = 0;

        try {
            $this->service->updateDetails($this->updateCommand($id, currency: 'USD'));
        } catch (InvalidValueException) {
            // expected
        }

        $this->assertSame(0, $this->branches->saveCount);
        $this->assertSame(0, $this->transaction->started);
    }

    // ---------------------------------------------------------------------
    // Activate / deactivate
    // ---------------------------------------------------------------------

    public function testDeactivateStopsABranchTrading(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->branches->released = [];

        $this->service->deactivate(new DeactivateBranch($id));

        $this->assertFalse($this->branches->get($id)->isActive());
        $this->assertSame([BranchDeactivated::class], $this->branches->releasedClasses());
    }

    public function testTheDefaultBranchCannotBeDeactivated(): void
    {
        // The aggregate's rule, surfaced through the service unchanged: an
        // installation with no active branch can take no bookings.
        $default = Branch::create(
            slug: Slug::fromString('main'),
            name: 'Main',
            timezone: Timezone::fromString('Asia/Riyadh'),
            currency: Currency::fromCode('SAR'),
            isDefault: true,
        );
        $default->assignId(BranchId::fromInt(9));
        $this->branches->seed($default);

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('default branch cannot be deactivated');

        $this->service->deactivate(new DeactivateBranch(BranchId::fromInt(9)));
    }

    public function testActivateReturnsABranchToTrading(): void
    {
        $id = $this->service->create($this->createCommand());
        $this->service->deactivate(new DeactivateBranch($id));

        $this->service->activate(new ActivateBranch($id));

        $this->assertTrue($this->branches->get($id)->isActive());
    }

    public function testRedundantActivationWritesNothing(): void
    {
        $id    = $this->service->create($this->createCommand());
        $saves = $this->branches->saveCount;

        $this->service->activate(new ActivateBranch($id));

        $this->assertSame($saves, $this->branches->saveCount);
    }

    public function testChangingStatusOnAnUnknownBranchIsRejected(): void
    {
        $this->expectException(BranchNotFoundException::class);

        $this->service->activate(new ActivateBranch(BranchId::fromInt(404)));
    }

    // ---------------------------------------------------------------------
    // Reading
    // ---------------------------------------------------------------------

    public function testListReturnsEveryBranchIncludingInactiveOnes(): void
    {
        // The admin list screen shows both; hiding inactive branches would leave
        // no route to reactivate one.
        $first = $this->service->create($this->createCommand());
        $this->service->create($this->createCommand(name: 'Jeddah'));
        $this->service->deactivate(new DeactivateBranch($first));

        $this->assertSame(2, $this->service->list(Pagination::firstPage())->total);
    }

    public function testGetReturnsTheAggregate(): void
    {
        $id = $this->service->create($this->createCommand());

        $this->assertSame('Riyadh Main', $this->service->get($id)->name());
    }

    // ---------------------------------------------------------------------
    // Transaction behaviour
    // ---------------------------------------------------------------------

    public function testAFailingWriteRollsBackAndDispatchesNothing(): void
    {
        $this->branches->failOnSave = new RuntimeException('database is on fire');

        try {
            $this->service->create($this->createCommand());
            self::fail('The repository failure must propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('database is on fire', $e->getMessage());
        }

        $this->assertSame(1, $this->transaction->rolledBack);
        $this->assertSame(0, $this->transaction->committed);
        $this->assertSame([], $this->branches->released);
    }

    public function testTheServiceExposesNoDelete(): void
    {
        // A branch is the parent of every customer, vehicle and booking, so
        // removing one would strand them (ADR-018).
        $this->assertFalse(method_exists(BranchService::class, 'delete'));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function createCommand(string $name = 'Riyadh Main'): CreateBranch
    {
        return new CreateBranch(
            name: $name,
            timezone: Timezone::fromString('Asia/Riyadh'),
            currency: Currency::fromCode('SAR'),
        );
    }

    private function updateCommand(
        BranchId $id,
        string $name = 'Riyadh Main',
        string $currency = 'SAR',
    ): UpdateBranchDetails {
        return new UpdateBranchDetails(
            branchId: $id,
            name: $name,
            timezone: Timezone::fromString('Asia/Riyadh'),
            currency: Currency::fromCode($currency),
        );
    }
}
