<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\ServiceCatalog;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceActivated;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceCreated;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceDeactivated;
use AutoWashManager\Domain\ServiceCatalog\Event\ServicePriceChanged;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceUpdated;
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
 * Mutation behaviour, the activate/deactivate toggle, and event recording.
 *
 * @covers \AutoWashManager\Domain\ServiceCatalog\Service
 * @covers \AutoWashManager\Domain\ServiceCatalog\ServiceStatus
 */
final class ServiceLifecycleTest extends TestCase
{
    private const BRANCH = 1;
    private const SERVICE = 9;

    // ---------------------------------------------------------------------
    // Creation event
    // ---------------------------------------------------------------------

    public function testCreationRecordsExactlyOneCreatedEvent(): void
    {
        $service = $this->newService();

        $this->assertTrue($service->hasRecordedEvents());

        $events = $service->releaseEvents();

        $this->assertCount(1, $events);
        $this->assertInstanceOf(ServiceCreated::class, $events[0]);
    }

    public function testTheCreatedEventHoldsAZeroIdBeforePersistence(): void
    {
        $events  = $this->newService()->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(ServiceCreated::class, $created);
        $this->assertSame(0, $created->serviceId);
        $this->assertSame(self::BRANCH, $created->branchId);
    }

    public function testReleasingEventsClearsTheBuffer(): void
    {
        $service = $this->newService();
        $service->releaseEvents();

        $this->assertFalse($service->hasRecordedEvents());
        $this->assertSame([], $service->releaseEvents());
    }

    public function testTheCreatedEventNameAndPayloadAreStable(): void
    {
        $events  = $this->newService()->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(ServiceCreated::class, $created);
        $this->assertSame('service_created', $created->name());
        $this->assertSame(['service_id' => 0, 'branch_id' => self::BRANCH], $created->payload());
    }

    // ---------------------------------------------------------------------
    // Rename
    // ---------------------------------------------------------------------

    public function testRenamingChangesTheNameAndRecordsAnUpdate(): void
    {
        $service = $this->persisted();
        $service->rename('Premium Wash');

        $this->assertSame('Premium Wash', $service->name());

        $event = $this->singleEvent($service);
        $this->assertInstanceOf(ServiceUpdated::class, $event);
        $this->assertTrue($event->changed('name'));
    }

    public function testRenamingNormalisesTheNewName(): void
    {
        $service = $this->persisted();
        $service->rename("  Premium   Wash  ");

        $this->assertSame('Premium Wash', $service->name());
    }

    public function testRenamingToTheSameNameIsANoOp(): void
    {
        $service = $this->persisted();
        $before  = $service->updatedAt();

        $service->rename('Exterior Wash');

        $this->assertFalse($service->hasRecordedEvents());
        $this->assertSame($before->getTimestamp(), $service->updatedAt()->getTimestamp());
    }

    public function testRenamingToAnEmptyNameIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->persisted()->rename('   ');
    }

    // ---------------------------------------------------------------------
    // Description
    // ---------------------------------------------------------------------

    public function testChangingTheDescriptionRecordsAnUpdate(): void
    {
        $service = $this->persisted();
        $service->changeDescription('Now with wax');

        $this->assertSame('Now with wax', $service->description());

        $event = $this->singleEvent($service);
        $this->assertInstanceOf(ServiceUpdated::class, $event);
        $this->assertTrue($event->changed('description'));
    }

    public function testClearingTheDescriptionIsARealChange(): void
    {
        $service = $this->persisted(description: 'Something');
        $service->changeDescription(null);

        $this->assertNull($service->description());
        $this->assertTrue($service->hasRecordedEvents());
    }

    public function testSettingTheSameDescriptionIsANoOp(): void
    {
        $service = $this->persisted(description: 'Something');
        $service->changeDescription('Something');

        $this->assertFalse($service->hasRecordedEvents());
    }

    // ---------------------------------------------------------------------
    // Price
    // ---------------------------------------------------------------------

    public function testChangingThePriceRecordsAPriceChangedEvent(): void
    {
        $service = $this->persisted();
        $service->changePrice($this->money(7500));

        $this->assertSame(7500, $service->price()->minorUnits);

        $event = $this->singleEvent($service);
        $this->assertInstanceOf(ServicePriceChanged::class, $event);
    }

    public function testThePriceChangedEventCarriesBothAmountsAndTheCurrency(): void
    {
        $service = $this->persisted();
        $service->changePrice($this->money(7500));

        $event = $this->singleEvent($service);

        $this->assertInstanceOf(ServicePriceChanged::class, $event);
        $this->assertSame(self::SERVICE, $event->serviceId);
        $this->assertSame(self::BRANCH, $event->branchId);
        $this->assertSame(5000, $event->previousMinorUnits);
        $this->assertSame(7500, $event->newMinorUnits);
        $this->assertSame('SAR', $event->currency);
    }

    public function testAPriceChangeIsNeverFoldedIntoAGenericUpdate(): void
    {
        // The two events must remain distinguishable even when they happen
        // together: money moving is not a detail edit.
        $service = $this->persisted();
        $service->rename('Premium Wash');
        $service->changePrice($this->money(9000));

        $events = $service->releaseEvents();

        $this->assertCount(2, $events);
        $this->assertInstanceOf(ServiceUpdated::class, $events[0]);
        $this->assertInstanceOf(ServicePriceChanged::class, $events[1]);
    }

    public function testSettingTheSamePriceIsANoOp(): void
    {
        $service = $this->persisted();
        $before  = $service->updatedAt();

        $service->changePrice($this->money(5000));

        $this->assertFalse($service->hasRecordedEvents());
        $this->assertSame($before->getTimestamp(), $service->updatedAt()->getTimestamp());
    }

    public function testAPriceInAnotherCurrencyIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('different currencies');

        $this->persisted()->changePrice(Money::fromMinorUnits(5000, Currency::fromCode('USD')));
    }

    public function testARejectedCurrencyLeavesThePriceUntouched(): void
    {
        $service = $this->persisted();

        try {
            $service->changePrice(Money::fromMinorUnits(9999, Currency::fromCode('USD')));
        } catch (InvalidValueException) {
            // expected
        }

        $this->assertSame(5000, $service->price()->minorUnits);
        $this->assertSame('SAR', $service->currency()->code);
        $this->assertFalse($service->hasRecordedEvents());
    }

    public function testANegativePriceIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('must not be negative');

        $this->persisted()->changePrice($this->money(-1));
    }

    public function testRepricingToZeroIsAllowed(): void
    {
        $service = $this->persisted();
        $service->changePrice($this->money(0));

        $this->assertSame(0, $service->price()->minorUnits);
    }

    // ---------------------------------------------------------------------
    // Duration
    // ---------------------------------------------------------------------

    public function testChangingTheDurationRecordsAnUpdate(): void
    {
        $service = $this->persisted();
        $service->changeDuration(45);

        $this->assertSame(45, $service->durationMinutes());

        $event = $this->singleEvent($service);
        $this->assertInstanceOf(ServiceUpdated::class, $event);
        $this->assertTrue($event->changed('duration_minutes'));
    }

    public function testSettingTheSameDurationIsANoOp(): void
    {
        $service = $this->persisted();
        $service->changeDuration(30);

        $this->assertFalse($service->hasRecordedEvents());
    }

    public function testAZeroDurationIsRejectedOnChange(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->persisted()->changeDuration(0);
    }

    // ---------------------------------------------------------------------
    // Visibility
    // ---------------------------------------------------------------------

    public function testHidingAServiceRecordsAnUpdate(): void
    {
        $service = $this->persisted();
        $service->changeVisibility(false);

        $this->assertFalse($service->isPublic());

        $event = $this->singleEvent($service);
        $this->assertInstanceOf(ServiceUpdated::class, $event);
        $this->assertTrue($event->changed('is_public'));
    }

    public function testSettingTheSameVisibilityIsANoOp(): void
    {
        $service = $this->persisted();
        $service->changeVisibility(true);

        $this->assertFalse($service->hasRecordedEvents());
    }

    public function testVisibilityIsIndependentOfStatus(): void
    {
        // An internal service is bookable by staff while never appearing on a
        // customer-facing form: hiding it must not retire it.
        $service = $this->persisted();
        $service->changeVisibility(false);

        $this->assertFalse($service->isPublic());
        $this->assertTrue($service->isActive());
    }

    // ---------------------------------------------------------------------
    // Display order
    // ---------------------------------------------------------------------

    public function testChangingTheDisplayOrderRecordsAnUpdate(): void
    {
        $service = $this->persisted();
        $service->changeDisplayOrder(5);

        $this->assertSame(5, $service->displayOrder());

        $event = $this->singleEvent($service);
        $this->assertInstanceOf(ServiceUpdated::class, $event);
        $this->assertTrue($event->changed('display_order'));
    }

    public function testSettingTheSameDisplayOrderIsANoOp(): void
    {
        $service = $this->persisted();
        $service->changeDisplayOrder(0);

        $this->assertFalse($service->hasRecordedEvents());
    }

    public function testANegativeDisplayOrderIsRejectedOnChange(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->persisted()->changeDisplayOrder(-2);
    }

    // ---------------------------------------------------------------------
    // Activate / deactivate — an idempotent toggle
    // ---------------------------------------------------------------------

    public function testDeactivatingRetiresTheService(): void
    {
        $service = $this->persisted();
        $service->deactivate();

        $this->assertSame(ServiceStatus::Inactive, $service->status());
        $this->assertFalse($service->isActive());
        $this->assertInstanceOf(ServiceDeactivated::class, $this->singleEvent($service));
    }

    public function testActivatingReturnsTheServiceToTheCatalogue(): void
    {
        $service = $this->persisted();
        $service->deactivate();
        $service->releaseEvents();

        $service->activate();

        $this->assertTrue($service->isActive());
        $this->assertInstanceOf(ServiceActivated::class, $this->singleEvent($service));
    }

    public function testActivatingAnActiveServiceIsIdempotent(): void
    {
        $service = $this->persisted();
        $before  = $service->updatedAt();

        $service->activate();

        $this->assertTrue($service->isActive());
        $this->assertFalse($service->hasRecordedEvents());
        $this->assertSame($before->getTimestamp(), $service->updatedAt()->getTimestamp());
    }

    public function testDeactivatingAnInactiveServiceIsIdempotent(): void
    {
        $service = $this->persisted();
        $service->deactivate();
        $service->releaseEvents();
        $before = $service->updatedAt();

        $service->deactivate();

        $this->assertFalse($service->isActive());
        $this->assertFalse($service->hasRecordedEvents());
        $this->assertSame($before->getTimestamp(), $service->updatedAt()->getTimestamp());
    }

    public function testTheToggleCanBeCycledFreely(): void
    {
        // Unlike Booking, there is no terminal state and no illegal transition.
        $service = $this->persisted();

        $service->deactivate();
        $service->activate();
        $service->deactivate();
        $service->activate();

        $this->assertTrue($service->isActive());
        $this->assertCount(4, $service->releaseEvents());
    }

    public function testARetiredServiceCanStillBeEdited(): void
    {
        // Retirement is not a freeze: an operator may correct a retired
        // service's details before bringing it back.
        $service = $this->persisted();
        $service->deactivate();
        $service->releaseEvents();

        $service->rename('Legacy Wash');
        $service->changePrice($this->money(1234));

        $this->assertSame('Legacy Wash', $service->name());
        $this->assertSame(1234, $service->price()->minorUnits);
    }

    // ---------------------------------------------------------------------
    // Update coalescing and timestamps
    // ---------------------------------------------------------------------

    public function testConsecutiveDetailChangesCoalesceIntoOneEvent(): void
    {
        $service = $this->persisted();

        $service->rename('Premium Wash');
        $service->changeDuration(45);
        $service->changeVisibility(false);

        $events = $service->releaseEvents();

        $this->assertCount(1, $events);

        $event = $events[0];
        $this->assertInstanceOf(ServiceUpdated::class, $event);
        $this->assertTrue($event->changed('name'));
        $this->assertTrue($event->changed('duration_minutes'));
        $this->assertTrue($event->changed('is_public'));
    }

    public function testCoalescedFieldsAreNotDuplicated(): void
    {
        $service = $this->persisted();

        $service->changeDuration(45);
        $service->changeDuration(60);

        $events = $service->releaseEvents();
        $event  = $events[0];

        $this->assertInstanceOf(ServiceUpdated::class, $event);
        $this->assertSame(['duration_minutes'], $event->changedFields);
    }

    public function testAChangeAdvancesUpdatedAt(): void
    {
        $service = $this->persisted();
        $before  = $service->updatedAt();

        $service->rename('Premium Wash', new DateTimeImmutable('2026-08-02 10:00:00', new DateTimeZone('UTC')));

        $this->assertGreaterThan($before->getTimestamp(), $service->updatedAt()->getTimestamp());
    }

    public function testCreatedAtNeverMoves(): void
    {
        $service = $this->persisted();
        $created = $service->createdAt();

        $service->rename('Premium Wash', new DateTimeImmutable('2026-09-09 10:00:00', new DateTimeZone('UTC')));

        $this->assertSame($created->getTimestamp(), $service->createdAt()->getTimestamp());
    }

    public function testEventsCarryTheIdentifiersOncePersisted(): void
    {
        $service = $this->persisted();
        $service->deactivate();

        $event = $this->singleEvent($service);

        $this->assertInstanceOf(ServiceDeactivated::class, $event);
        $this->assertSame(self::SERVICE, $event->serviceId);
        $this->assertSame(self::BRANCH, $event->branchId);
        $this->assertSame('service_deactivated', $event->name());
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function money(int $minorUnits, string $currency = 'SAR'): Money
    {
        return Money::fromMinorUnits($minorUnits, Currency::fromCode($currency));
    }

    private function singleEvent(Service $service): object
    {
        $events = $service->releaseEvents();

        $this->assertCount(1, $events);

        return $events[0];
    }

    private function newService(): Service
    {
        return Service::create(
            branchId: BranchId::fromInt(self::BRANCH),
            name: 'Exterior Wash',
            price: $this->money(5000),
            durationMinutes: 30,
        );
    }

    /**
     * A persisted, active service with its creation event already released, so
     * each test asserts only the events it causes.
     */
    private function persisted(?string $description = null): Service
    {
        $moment = new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC'));

        return Service::reconstitute(
            id: ServiceId::fromInt(self::SERVICE),
            branchId: BranchId::fromInt(self::BRANCH),
            name: 'Exterior Wash',
            description: $description,
            price: $this->money(5000),
            durationMinutes: 30,
            status: ServiceStatus::Active,
            isPublic: true,
            displayOrder: 0,
            createdAt: $moment,
            updatedAt: $moment,
        );
    }
}
