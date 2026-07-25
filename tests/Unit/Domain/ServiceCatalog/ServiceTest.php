<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\ServiceCatalog;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceCreated;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\ServiceCatalog\ServiceStatus;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Creation, validation, normalisation, identity and reconstitution.
 *
 * Mutation behaviour and events live in ServiceLifecycleTest.
 *
 * @covers \AutoWashManager\Domain\ServiceCatalog\Service
 */
final class ServiceTest extends TestCase
{
    private const BRANCH = 1;

    // ---------------------------------------------------------------------
    // Creation
    // ---------------------------------------------------------------------

    public function testANewServiceIsActiveAndNotPersisted(): void
    {
        $service = $this->newService();

        $this->assertSame(ServiceStatus::Active, $service->status());
        $this->assertTrue($service->isActive());
        $this->assertFalse($service->isPersisted());
        $this->assertNull($service->id());
    }

    public function testANewServiceIsPublicByDefault(): void
    {
        $this->assertTrue($this->newService()->isPublic());
    }

    public function testANewServiceHasZeroDisplayOrderByDefault(): void
    {
        $this->assertSame(0, $this->newService()->displayOrder());
    }

    public function testTheGivenFieldsAreExposed(): void
    {
        $service = $this->newService(
            name: 'Premium Wash',
            minorUnits: 12500,
            duration: 45,
            description: 'Includes wax',
            isPublic: false,
            displayOrder: 3,
        );

        $this->assertSame(self::BRANCH, $service->branchId()->toInt());
        $this->assertSame('Premium Wash', $service->name());
        $this->assertSame('Includes wax', $service->description());
        $this->assertSame(12500, $service->price()->minorUnits);
        $this->assertSame(45, $service->durationMinutes());
        $this->assertFalse($service->isPublic());
        $this->assertSame(3, $service->displayOrder());
    }

    public function testTimestampsAreSetAndEqualOnCreation(): void
    {
        $now     = new DateTimeImmutable('2026-07-24 12:00:00', new DateTimeZone('UTC'));
        $service = $this->newService(now: $now);

        $this->assertSame($now->getTimestamp(), $service->createdAt()->getTimestamp());
        $this->assertSame($now->getTimestamp(), $service->updatedAt()->getTimestamp());
        $this->assertSame('UTC', $service->createdAt()->getTimezone()->getName());
    }

    public function testATimestampInAnotherTimezoneIsStoredAsUtc(): void
    {
        $service = $this->newService(
            now: new DateTimeImmutable('2026-07-24 15:00:00', new DateTimeZone('Asia/Riyadh'))
        );

        $this->assertSame('2026-07-24T12:00:00+00:00', $service->createdAt()->format(DATE_ATOM));
    }

    // ---------------------------------------------------------------------
    // Name normalisation
    // ---------------------------------------------------------------------

    public function testTheNameIsTrimmedAndInnerWhitespaceCollapsed(): void
    {
        $this->assertSame('Full Valet', $this->newService(name: "  Full \n  Valet  ")->name());
    }

    public function testAnOverlongNameIsCapped(): void
    {
        $this->assertSame(150, mb_strlen($this->newService(name: str_repeat('a', 200))->name()));
    }

    public function testAnEmptyNameIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('must not be empty');

        $this->newService(name: '   ');
    }

    public function testAWhitespaceOnlyNameIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->newService(name: "\n\t ");
    }

    // ---------------------------------------------------------------------
    // Description normalisation
    // ---------------------------------------------------------------------

    public function testTheDescriptionIsTrimmed(): void
    {
        $this->assertSame('Hand finished', $this->newService(description: '   Hand finished   ')->description());
    }

    public function testABlankDescriptionBecomesNull(): void
    {
        $this->assertNull($this->newService(description: '    ')->description());
        $this->assertNull($this->newService(description: null)->description());
    }

    public function testAnOverlongDescriptionIsCapped(): void
    {
        $service = $this->newService(description: str_repeat('a', 6000));

        $this->assertNotNull($service->description());
        $this->assertSame(5000, mb_strlen($service->description()));
    }

    // ---------------------------------------------------------------------
    // Duration validation
    // ---------------------------------------------------------------------

    public function testAOneMinuteDurationIsTheMinimumAccepted(): void
    {
        $this->assertSame(1, $this->newService(duration: 1)->durationMinutes());
    }

    public function testAZeroDurationIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('at least one minute');

        $this->newService(duration: 0);
    }

    public function testANegativeDurationIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->newService(duration: -30);
    }

    // ---------------------------------------------------------------------
    // Price validation
    // ---------------------------------------------------------------------

    public function testAFreeServiceIsAllowed(): void
    {
        // Zero is legitimate — a complimentary or promotional service.
        $this->assertSame(0, $this->newService(minorUnits: 0)->price()->minorUnits);
    }

    public function testANegativePriceIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('must not be negative');

        $this->newService(minorUnits: -1);
    }

    public function testThePriceCarriesItsCurrency(): void
    {
        $service = $this->newService(currency: 'JPY');

        $this->assertSame('JPY', $service->price()->currency->code);
        $this->assertSame('JPY', $service->currency()->code);
    }

    public function testAZeroDecimalCurrencyIsRepresentedFaithfully(): void
    {
        // 1000 JPY is 1000 minor units, not 100000 — the exponent matters.
        $service = $this->newService(minorUnits: 1000, currency: 'JPY');

        $this->assertSame('1000', $service->price()->toDecimalString());
    }

    // ---------------------------------------------------------------------
    // Display order validation
    // ---------------------------------------------------------------------

    public function testANegativeDisplayOrderIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('must not be negative');

        $this->newService(displayOrder: -1);
    }

    public function testAZeroDisplayOrderIsAccepted(): void
    {
        $this->assertSame(0, $this->newService(displayOrder: 0)->displayOrder());
    }

    // ---------------------------------------------------------------------
    // Identity
    // ---------------------------------------------------------------------

    public function testRequireIdThrowsBeforePersistence(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('has not been persisted');

        $this->newService()->requireId();
    }

    public function testAssignIdMakesTheServicePersisted(): void
    {
        $service = $this->newService();
        $service->assignId(ServiceId::fromInt(77));

        $this->assertTrue($service->isPersisted());
        $this->assertSame(77, $service->requireId()->toInt());
    }

    public function testAnIdentifierCannotBeReassigned(): void
    {
        $service = $this->newService();
        $service->assignId(ServiceId::fromInt(1));

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('cannot be reassigned');

        $service->assignId(ServiceId::fromInt(2));
    }

    public function testAssignIdBackfillsTheCreatedEvent(): void
    {
        $service = $this->newService();
        $service->assignId(ServiceId::fromInt(42));

        $events  = $service->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(ServiceCreated::class, $created);
        $this->assertSame(42, $created->serviceId);
        $this->assertSame(self::BRANCH, $created->branchId, 'Backfill must preserve the branch.');
    }

    // ---------------------------------------------------------------------
    // Branch immutability
    // ---------------------------------------------------------------------

    public function testThereIsNoWayToChangeTheBranch(): void
    {
        // Structural, not behavioural: the absence of a mutator is the guarantee.
        // A service offered elsewhere is a different service, priced by that
        // branch in that branch's currency.
        $this->assertFalse(
            method_exists(Service::class, 'changeBranch'),
            'Branch must be immutable — no mutator may exist.'
        );
        $this->assertFalse(method_exists(Service::class, 'moveToBranch'));
        $this->assertFalse(method_exists(Service::class, 'setBranchId'));
    }

    public function testThereIsNoWayToChangeTheCurrencyIndependently(): void
    {
        $this->assertFalse(
            method_exists(Service::class, 'changeCurrency'),
            'Currency follows the branch and may never be changed on a service directly.'
        );
    }

    public function testThereIsNoDeleteOnTheAggregate(): void
    {
        $this->assertFalse(method_exists(Service::class, 'delete'), 'Retirement is deactivate() (ADR-018).');
    }

    // ---------------------------------------------------------------------
    // Reconstitution
    // ---------------------------------------------------------------------

    public function testReconstituteRecordsNoEvents(): void
    {
        $service = $this->reconstituted();

        $this->assertFalse($service->hasRecordedEvents());
        $this->assertSame([], $service->releaseEvents());
    }

    public function testReconstitutePreservesEveryField(): void
    {
        $created = new DateTimeImmutable('2026-01-01 08:00:00', new DateTimeZone('UTC'));
        $updated = new DateTimeImmutable('2026-02-02 09:30:00', new DateTimeZone('UTC'));

        $service = $this->reconstituted(
            status: ServiceStatus::Inactive,
            createdAt: $created,
            updatedAt: $updated,
        );

        $this->assertSame(9, $service->requireId()->toInt());
        $this->assertSame(ServiceStatus::Inactive, $service->status());
        $this->assertFalse($service->isActive());
        $this->assertSame($created->getTimestamp(), $service->createdAt()->getTimestamp());
        $this->assertSame($updated->getTimestamp(), $service->updatedAt()->getTimestamp());
    }

    public function testAReconstitutedServiceCannotBeAssignedANewId(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->reconstituted()->assignId(ServiceId::fromInt(123));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function newService(
        string $name = 'Exterior Wash',
        int $minorUnits = 5000,
        int $duration = 30,
        ?string $description = null,
        bool $isPublic = true,
        int $displayOrder = 0,
        string $currency = 'SAR',
        ?DateTimeImmutable $now = null,
    ): Service {
        return Service::create(
            branchId: BranchId::fromInt(self::BRANCH),
            name: $name,
            price: Money::fromMinorUnits($minorUnits, Currency::fromCode($currency)),
            durationMinutes: $duration,
            description: $description,
            isPublic: $isPublic,
            displayOrder: $displayOrder,
            now: $now,
        );
    }

    private function reconstituted(
        ServiceStatus $status = ServiceStatus::Active,
        ?DateTimeImmutable $createdAt = null,
        ?DateTimeImmutable $updatedAt = null,
    ): Service {
        $moment = new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC'));

        return Service::reconstitute(
            id: ServiceId::fromInt(9),
            branchId: BranchId::fromInt(self::BRANCH),
            name: 'Exterior Wash',
            description: null,
            price: Money::fromMinorUnits(5000, Currency::fromCode('SAR')),
            durationMinutes: 30,
            status: $status,
            isPublic: true,
            displayOrder: 0,
            createdAt: $createdAt ?? $moment,
            updatedAt: $updatedAt ?? $moment,
        );
    }
}
