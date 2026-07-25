<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Shared\Aggregate;

use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingLine;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\Name\PersonName;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\Shared\Aggregate\AggregateRoot;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Event\AggregateIdBackfill;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Shared\Timezone;
use AutoWashManager\Domain\Staff\Staff;
use AutoWashManager\Domain\Staff\StaffId;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleType;
use AutoWashManager\Domain\WashBay\WashBay;
use AutoWashManager\Domain\WashBay\WashBayId;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * The project-wide invariant: once an aggregate has been given its identifier,
 * no event it publishes may still carry the placeholder.
 *
 * WHY THIS TEST IS NOT PER-MODULE. Each aggregate used to backfill only its own
 * `...Created` event, naming that one class by hand. Every module's suite proved
 * the case its author had thought about, and no suite proved the case none of
 * them had: an aggregate mutated before its first save, publishing an `Updated`,
 * a `Deactivated` or a transition event with a zero. Seven passing module suites
 * and the invariant still broken is precisely the shape of that failure — so the
 * invariant is asserted once, over every aggregate, from the outside.
 *
 * Each case below records at least one NON-creation event before assignId(),
 * because that is the path that used to leak.
 *
 * @covers \AutoWashManager\Domain\Shared\Aggregate\RecordsDomainEvents
 * @covers \AutoWashManager\Domain\Shared\Event\AggregateIdBackfill
 */
final class NoPlaceholderIdEscapesTest extends TestCase
{
    private const ASSIGNED_ID = 77;

    /**
     * @dataProvider everyAggregate
     */
    public function testNoEventCarriesThePlaceholderAfterAssignId(callable $build): void
    {
        /** @var AggregateRoot $aggregate */
        $aggregate = $build(self::ASSIGNED_ID);

        foreach ($aggregate->releaseEvents() as $event) {
            $payload = $event->payload();
            $first   = array_key_first($payload);

            $this->assertNotNull($first);
            $this->assertNotSame(
                AggregateIdBackfill::PLACEHOLDER,
                $payload[$first],
                sprintf('%s escaped carrying a placeholder id.', $event::class)
            );
        }
    }

    /**
     * @dataProvider everyAggregate
     */
    public function testEveryEventCarriesTheAssignedId(callable $build): void
    {
        /** @var AggregateRoot $aggregate */
        $aggregate = $build(self::ASSIGNED_ID);

        $events = $aggregate->releaseEvents();

        $this->assertNotSame([], $events, 'The fixture must record something to be meaningful.');

        foreach ($events as $event) {
            $payload = $event->payload();
            $first   = array_key_first($payload);

            $this->assertNotNull($first);
            $this->assertSame(
                self::ASSIGNED_ID,
                $payload[$first],
                sprintf('%s did not receive the assigned id.', $event::class)
            );
        }
    }

    /**
     * @dataProvider everyAggregate
     */
    public function testMoreThanOneEventIsBuffered(callable $build): void
    {
        // Guards the fixtures themselves: if a case recorded only its creation
        // event, it would pass the assertions above without exercising the
        // behaviour that used to be broken.
        /** @var AggregateRoot $aggregate */
        $aggregate = $build(self::ASSIGNED_ID);

        $this->assertGreaterThan(1, count($aggregate->releaseEvents()));
    }

    /**
     * @dataProvider everyAggregate
     */
    public function testTheBackfillCreatesNoDuplicateEvents(callable $build): void
    {
        $before = $build(null);
        $after  = $build(self::ASSIGNED_ID);

        $this->assertCount(
            count($before->releaseEvents()),
            $after->releaseEvents(),
            'Backfilling must rewrite events, never add or drop one.'
        );
    }

    /**
     * @dataProvider everyAggregate
     */
    public function testEventOrderingIsPreserved(callable $build): void
    {
        $before = array_map(
            static fn (object $e): string => $e::class,
            $build(null)->releaseEvents()
        );

        $after = array_map(
            static fn (object $e): string => $e::class,
            $build(self::ASSIGNED_ID)->releaseEvents()
        );

        $this->assertSame($before, $after);
    }

    /**
     * @dataProvider everyAggregate
     */
    public function testNothingIsRewrittenBeforeAssignId(callable $build): void
    {
        // The placeholder must survive until an id genuinely exists. An
        // aggregate that has never been persisted has no id to publish, and
        // inventing one would be worse than the zero.
        $aggregate = $build(null);

        $sawPlaceholder = false;

        foreach ($aggregate->releaseEvents() as $event) {
            $payload = $event->payload();
            $first   = array_key_first($payload);

            $this->assertNotNull($first);
            $sawPlaceholder = $sawPlaceholder || AggregateIdBackfill::PLACEHOLDER === $payload[$first];
        }

        $this->assertTrue($sawPlaceholder, 'Before assignId() the placeholder must still be there.');
    }

    /**
     * Every aggregate root in the project, each built unpersisted, mutated so it
     * records a non-creation event, and optionally given an id.
     *
     * @return array<string, array{callable(?int): AggregateRoot}>
     */
    public static function everyAggregate(): array
    {
        return [
            'Branch' => [static function (?int $id): AggregateRoot {
                $branch = Branch::create(
                    slug: Slug::fromString('main'),
                    name: 'Main',
                    timezone: Timezone::fromString('Asia/Riyadh'),
                    currency: Currency::fromCode('SAR'),
                );
                $branch->rename('Renamed');
                $branch->deactivate();

                if (null !== $id) {
                    $branch->assignId(BranchId::fromInt($id));
                }

                return $branch;
            }],

            'Customer' => [static function (?int $id): AggregateRoot {
                $customer = Customer::create(
                    branchId: BranchId::fromInt(1),
                    name: PersonName::of('Sara', 'Ahmed'),
                    phone: PhoneNumber::fromInput('+966500000123'),
                );
                $customer->changeNotes('A note');
                $customer->deactivate();

                if (null !== $id) {
                    $customer->assignId(CustomerId::fromInt($id));
                }

                return $customer;
            }],

            'Vehicle' => [static function (?int $id): AggregateRoot {
                $vehicle = Vehicle::register(
                    branchId: BranchId::fromInt(1),
                    customerId: CustomerId::fromInt(1),
                    plate: PlateNumber::fromString('ABC 1234'),
                    type: VehicleType::Car,
                );
                $vehicle->changeNotes('A note');
                $vehicle->deactivate();

                if (null !== $id) {
                    $vehicle->assignId(VehicleId::fromInt($id));
                }

                return $vehicle;
            }],

            'Service' => [static function (?int $id): AggregateRoot {
                $service = Service::create(
                    branchId: BranchId::fromInt(1),
                    name: 'Exterior Wash',
                    price: Money::fromMinorUnits(5000, Currency::fromCode('SAR')),
                    durationMinutes: 30,
                );
                $service->changePrice(Money::fromMinorUnits(6000, Currency::fromCode('SAR')));
                $service->deactivate();

                if (null !== $id) {
                    $service->assignId(ServiceId::fromInt($id));
                }

                return $service;
            }],

            'Staff' => [static function (?int $id): AggregateRoot {
                $staff = Staff::create(
                    branchId: BranchId::fromInt(1),
                    fullName: 'Sara Ahmed',
                );
                $staff->rename('Sara Al-Otaibi');
                $staff->deactivate();

                if (null !== $id) {
                    $staff->assignId(StaffId::fromInt($id));
                }

                return $staff;
            }],

            'WashBay' => [static function (?int $id): AggregateRoot {
                $bay = WashBay::create(
                    branchId: BranchId::fromInt(1),
                    name: 'Bay 1',
                );
                $bay->rename('Tunnel');
                $bay->deactivate();

                if (null !== $id) {
                    $bay->assignId(WashBayId::fromInt($id));
                }

                return $bay;
            }],

            'Booking' => [static function (?int $id): AggregateRoot {
                $booking = Booking::schedule(
                    branchId: BranchId::fromInt(1),
                    customerId: CustomerId::fromInt(1),
                    vehicleId: VehicleId::fromInt(1),
                    reference: BookingReference::fromString('AWM-2026-000001'),
                    start: new DateTimeImmutable('2026-08-01 09:00:00', new DateTimeZone('UTC')),
                    lines: [
                        BookingLine::create(
                            serviceId: 1,
                            name: 'Exterior Wash',
                            unitPrice: Money::fromMinorUnits(5000, Currency::fromCode('SAR')),
                            durationMinutes: 30,
                            quantity: 1,
                        ),
                    ],
                );
                // Transition events, the Booking-specific case: these were never
                // backfilled by the old per-class rewrite.
                $booking->start();
                $booking->complete();

                if (null !== $id) {
                    $booking->assignId(BookingId::fromInt($id));
                }

                return $booking;
            }],
        ];
    }
}
