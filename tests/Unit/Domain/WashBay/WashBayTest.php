<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\WashBay;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\WashBay\Event\WashBayCreated;
use AutoWashManager\Domain\WashBay\WashBay;
use AutoWashManager\Domain\WashBay\WashBayId;
use AutoWashManager\Domain\WashBay\WashBayStatus;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Creation, validation, normalisation, identity and reconstitution.
 *
 * Mutation behaviour and events live in WashBayLifecycleTest.
 *
 * @covers \AutoWashManager\Domain\WashBay\WashBay
 */
final class WashBayTest extends TestCase
{
    private const BRANCH = 1;

    // ---------------------------------------------------------------------
    // Creation
    // ---------------------------------------------------------------------

    public function testANewBayIsActiveAndNotPersisted(): void
    {
        $bay = $this->newBay();

        $this->assertSame(WashBayStatus::Active, $bay->status());
        $this->assertTrue($bay->isActive());
        $this->assertFalse($bay->isPersisted());
        $this->assertNull($bay->id());
    }

    public function testTheGivenFieldsAreExposed(): void
    {
        $bay = $this->newBay(name: 'Bay 2', displayOrder: 3);

        $this->assertSame(self::BRANCH, $bay->branchId()->toInt());
        $this->assertSame('Bay 2', $bay->name());
        $this->assertSame(3, $bay->displayOrder());
    }

    public function testDisplayOrderDefaultsToZero(): void
    {
        $this->assertSame(0, $this->newBay()->displayOrder());
    }

    public function testTimestampsAreSetAndEqualOnCreation(): void
    {
        $now = new DateTimeImmutable('2026-07-24 12:00:00', new DateTimeZone('UTC'));
        $bay = $this->newBay(now: $now);

        $this->assertSame($now->getTimestamp(), $bay->createdAt()->getTimestamp());
        $this->assertSame($now->getTimestamp(), $bay->updatedAt()->getTimestamp());
        $this->assertSame('UTC', $bay->createdAt()->getTimezone()->getName());
    }

    public function testATimestampInAnotherTimezoneIsStoredAsUtc(): void
    {
        $bay = $this->newBay(
            now: new DateTimeImmutable('2026-07-24 15:00:00', new DateTimeZone('Asia/Riyadh'))
        );

        $this->assertSame('2026-07-24T12:00:00+00:00', $bay->createdAt()->format(DATE_ATOM));
    }

    // ---------------------------------------------------------------------
    // Name normalisation
    // ---------------------------------------------------------------------

    public function testTheNameIsTrimmedAndInnerWhitespaceCollapsed(): void
    {
        $this->assertSame('Bay 2', $this->newBay(name: "  Bay \n  2  ")->name());
    }

    public function testAnOverlongNameIsCapped(): void
    {
        // A label is a marker, not prose: the cap is 100, below the 150 that
        // Service and Staff names allow.
        $this->assertSame(100, mb_strlen($this->newBay(name: str_repeat('a', 200))->name()));
    }

    public function testAnEmptyNameIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('must not be empty');

        $this->newBay(name: '   ');
    }

    public function testAWhitespaceOnlyNameIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->newBay(name: "\n\t ");
    }

    public function testANonLatinNameIsPreserved(): void
    {
        // Labels are mb_-handled throughout; a branch in Jeddah will have them.
        $bay = $this->newBay(name: 'مغسلة ١');

        $this->assertSame('مغسلة ١', $bay->name());
    }

    // ---------------------------------------------------------------------
    // Display order validation
    // ---------------------------------------------------------------------

    public function testANegativeDisplayOrderIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('must not be negative');

        $this->newBay(displayOrder: -1);
    }

    public function testAZeroDisplayOrderIsAccepted(): void
    {
        $this->assertSame(0, $this->newBay(displayOrder: 0)->displayOrder());
    }

    // ---------------------------------------------------------------------
    // Identity
    // ---------------------------------------------------------------------

    public function testRequireIdThrowsBeforePersistence(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('has not been persisted');

        $this->newBay()->requireId();
    }

    public function testAssignIdMakesTheRecordPersisted(): void
    {
        $bay = $this->newBay();
        $bay->assignId(WashBayId::fromInt(77));

        $this->assertTrue($bay->isPersisted());
        $this->assertSame(77, $bay->requireId()->toInt());
    }

    public function testAnIdentifierCannotBeReassigned(): void
    {
        $bay = $this->newBay();
        $bay->assignId(WashBayId::fromInt(1));

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('cannot be reassigned');

        $bay->assignId(WashBayId::fromInt(2));
    }

    public function testAssignIdBackfillsTheCreatedEvent(): void
    {
        $bay = $this->newBay();
        $bay->assignId(WashBayId::fromInt(42));

        $events  = $bay->releaseEvents();
        $created = $events[0];

        $this->assertInstanceOf(WashBayCreated::class, $created);
        $this->assertSame(42, $created->washBayId);
        $this->assertSame(self::BRANCH, $created->branchId, 'Backfill must preserve the branch.');
    }

    // ---------------------------------------------------------------------
    // Scope guards — what this aggregate deliberately does not do
    // ---------------------------------------------------------------------

    public function testThereIsNoWayToChangeTheBranch(): void
    {
        // Structural, not behavioural: the absence of a mutator is the guarantee.
        // A bay is a fixed physical structure.
        $this->assertFalse(method_exists(WashBay::class, 'changeBranch'));
        $this->assertFalse(method_exists(WashBay::class, 'moveToBranch'));
        $this->assertFalse(method_exists(WashBay::class, 'setBranchId'));
    }

    public function testThereIsNoDeleteOnTheAggregate(): void
    {
        $this->assertFalse(
            method_exists(WashBay::class, 'delete'),
            'A decommissioned bay is deactivated (ADR-018).'
        );
    }

    public function testTheAggregateCarriesNoSchedulingOrOccupancyConcerns(): void
    {
        // Occupancy is derived from bookings over a time range. If one of these
        // ever appears here, the bay has become a second source of truth about
        // the schedule, and it will disagree with the booking table.
        foreach (
            [
                'occupy', 'release', 'isOccupied', 'isAvailableAt', 'currentBooking',
                'assignBooking', 'setOpeningHours', 'scheduleMaintenance', 'setCapacity',
            ] as $method
        ) {
            $this->assertFalse(
                method_exists(WashBay::class, $method),
                sprintf('%s() belongs to the scheduling module, not the WashBay aggregate.', $method)
            );
        }
    }

    public function testThereIsNoMaintenanceStatus(): void
    {
        // Being out of service is time-bounded, and a flag cannot express a
        // window. Availability belongs to Calendar/Scheduling.
        $this->assertSame(
            ['Active', 'Inactive'],
            array_map(static fn (WashBayStatus $case): string => $case->name, WashBayStatus::cases())
        );
    }

    // ---------------------------------------------------------------------
    // Reconstitution
    // ---------------------------------------------------------------------

    public function testReconstituteRecordsNoEvents(): void
    {
        $bay = $this->reconstituted();

        $this->assertFalse($bay->hasRecordedEvents());
        $this->assertSame([], $bay->releaseEvents());
    }

    public function testReconstitutePreservesEveryField(): void
    {
        $created = new DateTimeImmutable('2026-01-01 08:00:00', new DateTimeZone('UTC'));
        $updated = new DateTimeImmutable('2026-02-02 09:30:00', new DateTimeZone('UTC'));

        $bay = $this->reconstituted(
            status: WashBayStatus::Inactive,
            createdAt: $created,
            updatedAt: $updated,
        );

        $this->assertSame(9, $bay->requireId()->toInt());
        $this->assertSame(WashBayStatus::Inactive, $bay->status());
        $this->assertFalse($bay->isActive());
        $this->assertSame($created->getTimestamp(), $bay->createdAt()->getTimestamp());
        $this->assertSame($updated->getTimestamp(), $bay->updatedAt()->getTimestamp());
    }

    public function testAReconstitutedRecordCannotBeAssignedANewId(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->reconstituted()->assignId(WashBayId::fromInt(123));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function newBay(
        string $name = 'Bay 1',
        int $displayOrder = 0,
        ?DateTimeImmutable $now = null,
    ): WashBay {
        return WashBay::create(
            branchId: BranchId::fromInt(self::BRANCH),
            name: $name,
            displayOrder: $displayOrder,
            now: $now,
        );
    }

    private function reconstituted(
        WashBayStatus $status = WashBayStatus::Active,
        ?DateTimeImmutable $createdAt = null,
        ?DateTimeImmutable $updatedAt = null,
    ): WashBay {
        $moment = new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC'));

        return WashBay::reconstitute(
            id: WashBayId::fromInt(9),
            branchId: BranchId::fromInt(self::BRANCH),
            name: 'Bay 1',
            status: $status,
            displayOrder: 0,
            createdAt: $createdAt ?? $moment,
            updatedAt: $updatedAt ?? $moment,
        );
    }
}
