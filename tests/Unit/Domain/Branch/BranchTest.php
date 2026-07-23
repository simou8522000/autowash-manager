<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Branch;

use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchStatus;
use AutoWashManager\Domain\Branch\CurrencyChangeGuardInterface;
use AutoWashManager\Domain\Branch\DayOfWeek;
use AutoWashManager\Domain\Branch\Event\BranchActivated;
use AutoWashManager\Domain\Branch\Event\BranchCreated;
use AutoWashManager\Domain\Branch\Event\BranchDeactivated;
use AutoWashManager\Domain\Branch\Event\BranchUpdated;
use AutoWashManager\Domain\Branch\NoFinancialRecordsGuard;
use AutoWashManager\Domain\Branch\OperatingHours;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Branch\WeeklySchedule;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Timezone;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWashManager\Domain\Branch\Branch
 * @covers \AutoWashManager\Domain\Branch\BranchStatus
 * @covers \AutoWashManager\Domain\Branch\Slug
 */
final class BranchTest extends TestCase
{
    private function newBranch(bool $isDefault = false): Branch
    {
        return Branch::create(
            slug: Slug::fromString('jeddah-north'),
            name: 'Jeddah North',
            timezone: Timezone::fromString('Asia/Riyadh'),
            currency: Currency::fromCode('SAR'),
            isDefault: $isDefault,
        );
    }

    // ---------------------------------------------------------------------
    // Creation
    // ---------------------------------------------------------------------

    public function testANewBranchIsActiveAndClosed(): void
    {
        $branch = $this->newBranch();

        $this->assertTrue($branch->isActive());
        $this->assertTrue($branch->schedule()->isNeverOpen(), 'A new branch must start closed.');
        $this->assertFalse($branch->isPersisted());
        $this->assertNull($branch->id());
    }

    public function testCreationRecordsABranchCreatedEvent(): void
    {
        $events = $this->newBranch()->releaseEvents();

        $this->assertCount(1, $events);
        $this->assertInstanceOf(BranchCreated::class, $events[0]);
    }

    public function testCreatedEventCarriesTheIdentifierOnceAssigned(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(42));

        $events = $branch->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(BranchCreated::class, $created);
        $this->assertSame(42, $created->branchId);
    }

    public function testEmptyNameIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        Branch::create(
            Slug::fromString('x'),
            '   ',
            Timezone::utc(),
            Currency::fromCode('USD'),
        );
    }

    // ---------------------------------------------------------------------
    // Identity assignment
    // ---------------------------------------------------------------------

    public function testAssigningIdTwiceIsRejected(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(1));

        $this->expectException(InvalidValueException::class);

        $branch->assignId(BranchId::fromInt(2));
    }

    public function testRequireIdThrowsBeforePersistence(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->newBranch()->requireId();
    }

    // ---------------------------------------------------------------------
    // Activation / deactivation
    // ---------------------------------------------------------------------

    public function testDeactivationChangesStatusAndRecordsEvent(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(5));
        $branch->releaseEvents(); // clear the creation event

        $branch->deactivate();

        $this->assertFalse($branch->isActive());
        $this->assertSame(BranchStatus::Inactive, $branch->status());

        $events = $branch->releaseEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(BranchDeactivated::class, $events[0]);
    }

    public function testReactivationRecordsActivatedEvent(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(5));
        $branch->deactivate();
        $branch->releaseEvents();

        $branch->activate();

        $this->assertTrue($branch->isActive());
        $events = $branch->releaseEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(BranchActivated::class, $events[0]);
    }

    public function testDeactivationIsIdempotent(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(5));
        $branch->deactivate();
        $branch->releaseEvents();

        $branch->deactivate();

        $this->assertSame([], $branch->releaseEvents(), 'Deactivating twice must record no second event.');
    }

    public function testActivationIsIdempotent(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(5));
        $branch->releaseEvents();

        // Already active.
        $branch->activate();

        $this->assertSame([], $branch->releaseEvents());
    }

    /**
     * The default branch must not be deactivable, or an install can be left with
     * nowhere to take bookings.
     */
    public function testTheDefaultBranchCannotBeDeactivated(): void
    {
        $branch = $this->newBranch(isDefault: true);
        $branch->assignId(BranchId::fromInt(1));

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessageMatches('/default branch cannot be deactivated/');

        $branch->deactivate();
    }

    public function testDeactivatedBranchIsNeverOpen(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(5));
        $branch->changeSchedule(
            WeeklySchedule::sameHoursOn(DayOfWeek::all(), OperatingHours::allDay())
        );
        $branch->deactivate();

        // Even though the schedule says open 24/7, a closed branch is not open.
        $instant = new DateTimeImmutable('2026-08-03 12:00', new DateTimeZone('UTC'));
        $this->assertFalse($branch->isOpenAt($instant));
    }

    // ---------------------------------------------------------------------
    // Slug stability
    // ---------------------------------------------------------------------

    public function testRenamingDoesNotChangeTheSlug(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(5));
        $branch->releaseEvents();

        $originalSlug = $branch->slug()->value;
        $branch->rename('Jeddah Al-Rawdah');

        $this->assertSame('Jeddah Al-Rawdah', $branch->name());
        $this->assertSame($originalSlug, $branch->slug()->value, 'The slug must be stable across renames.');
    }

    public function testRenamingRecordsAnUpdateEvent(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(5));
        $branch->releaseEvents();

        $branch->rename('New Name');

        $events = $branch->releaseEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(BranchUpdated::class, $events[0]);
        $this->assertTrue($events[0]->changed('name'));
    }

    public function testRenamingToTheSameNameRecordsNothing(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(5));
        $branch->releaseEvents();

        $branch->rename('Jeddah North');

        $this->assertSame([], $branch->releaseEvents());
    }

    public function testMultipleChangesCoalesceIntoOneUpdateEvent(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(5));
        $branch->releaseEvents();

        $branch->rename('New Name');
        $branch->changeTimezone(Timezone::fromString('Europe/London'));

        $events = $branch->releaseEvents();
        $this->assertCount(1, $events, 'A multi-field save should produce a single update event.');
        $this->assertInstanceOf(BranchUpdated::class, $events[0]);
        $this->assertTrue($events[0]->changed('name'));
        $this->assertTrue($events[0]->changed('timezone'));
    }

    // ---------------------------------------------------------------------
    // Currency change guard
    // ---------------------------------------------------------------------

    public function testCurrencyChangeIsAllowedWhenTheGuardPermits(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(5));
        $branch->releaseEvents();

        $branch->changeCurrency(Currency::fromCode('USD'), new NoFinancialRecordsGuard());

        $this->assertSame('USD', $branch->currency()->code);
    }

    public function testCurrencyChangeIsBlockedWhenFinancialRecordsExist(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(5));

        $blockingGuard = new class implements CurrencyChangeGuardInterface {
            public function allowsCurrencyChange(BranchId $branchId): bool
            {
                return false;
            }
        };

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessageMatches('/financial records/');

        $branch->changeCurrency(Currency::fromCode('USD'), $blockingGuard);
    }

    public function testChangingToTheSameCurrencyIsANoOpEvenWithABlockingGuard(): void
    {
        $branch = $this->newBranch();
        $branch->assignId(BranchId::fromInt(5));
        $branch->releaseEvents();

        $blockingGuard = new class implements CurrencyChangeGuardInterface {
            public function allowsCurrencyChange(BranchId $branchId): bool
            {
                return false;
            }
        };

        // Same currency: no change, so the guard is never consulted.
        $branch->changeCurrency(Currency::fromCode('SAR'), $blockingGuard);

        $this->assertSame('SAR', $branch->currency()->code);
        $this->assertSame([], $branch->releaseEvents());
    }

    // ---------------------------------------------------------------------
    // UTC timestamps
    // ---------------------------------------------------------------------

    public function testTimestampsAreStoredInUtc(): void
    {
        $riyadhNow = new DateTimeImmutable('2026-08-03 15:00', new DateTimeZone('Asia/Riyadh'));

        $branch = Branch::create(
            Slug::fromString('x'),
            'X',
            Timezone::utc(),
            Currency::fromCode('USD'),
            now: $riyadhNow,
        );

        $this->assertSame('UTC', $branch->createdAt()->getTimezone()->getName());
        $this->assertSame('12:00', $branch->createdAt()->format('H:i'), '15:00 Riyadh is 12:00 UTC.');
    }

    public function testUpdatingAdvancesUpdatedAtButNotCreatedAt(): void
    {
        $created = new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC'));
        $branch  = Branch::create(
            Slug::fromString('x'),
            'X',
            Timezone::utc(),
            Currency::fromCode('USD'),
            now: $created,
        );
        $branch->assignId(BranchId::fromInt(5));

        $later = new DateTimeImmutable('2026-08-05 10:00', new DateTimeZone('UTC'));
        $branch->rename('Y', $later);

        $this->assertSame('2026-08-01 10:00', $branch->createdAt()->format('Y-m-d H:i'));
        $this->assertSame('2026-08-05 10:00', $branch->updatedAt()->format('Y-m-d H:i'));
    }

    // ---------------------------------------------------------------------
    // reconstitute
    // ---------------------------------------------------------------------

    public function testReconstituteRecordsNoEvents(): void
    {
        $branch = Branch::reconstitute(
            id: BranchId::fromInt(5),
            slug: Slug::fromString('jeddah-north'),
            name: 'Jeddah North',
            status: BranchStatus::Active,
            timezone: Timezone::fromString('Asia/Riyadh'),
            currency: Currency::fromCode('SAR'),
            schedule: WeeklySchedule::closed(),
            phone: null,
            email: null,
            addressLines: [],
            city: null,
            countryCode: null,
            isDefault: false,
            createdAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
            updatedAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
        );

        $this->assertFalse($branch->hasRecordedEvents(), 'Rebuilding from storage is not a business event.');
        $this->assertTrue($branch->isPersisted());
    }
}
