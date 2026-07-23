<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Infrastructure\Persistence\Branch;

use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchStatus;
use AutoWashManager\Domain\Branch\DayOfWeek;
use AutoWashManager\Domain\Branch\OperatingHours;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Branch\TimeOfDay;
use AutoWashManager\Domain\Branch\WeeklySchedule;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Shared\Timezone;
use AutoWashManager\Infrastructure\Persistence\Branch\BranchMapper;
use AutoWashManager\Infrastructure\Persistence\Branch\WeeklyScheduleSerializer;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWashManager\Infrastructure\Persistence\Branch\BranchMapper
 */
final class BranchMapperTest extends TestCase
{
    private BranchMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new BranchMapper(new WeeklyScheduleSerializer());
    }

    /**
     * The database returns every column as a STRING. The mapper must convert,
     * never assume a native type survived.
     */
    public function testHydratesFromAllStringRowAsWpdbReturns(): void
    {
        $branch = $this->mapper->toEntity([
            'id'              => '42',
            'slug'            => 'jeddah-north',
            'name'            => 'Jeddah North',
            'status'          => 'active',
            'timezone'        => 'Asia/Riyadh',
            'currency'        => 'SAR',
            'operating_hours' => '{"v":1,"days":{"monday":[{"open":"08:00","close":"18:00"}]}}',
            'phone'           => '+966501234567',
            'email'           => 'branch@example.com',
            'address_line_1'  => 'King Road',
            'address_line_2'  => null,
            'city'            => 'Jeddah',
            'country_code'    => 'SA',
            'is_default'      => '1',
            'created_at'      => '2026-08-01 10:00:00',
            'updated_at'      => '2026-08-02 11:30:00',
        ]);

        $this->assertSame(42, $branch->requireId()->toInt());
        $this->assertSame('jeddah-north', $branch->slug()->value);
        $this->assertSame(BranchStatus::Active, $branch->status());
        $this->assertSame('Asia/Riyadh', $branch->timezone()->identifier);
        $this->assertSame('SAR', $branch->currency()->code);
        $this->assertSame('+966501234567', $branch->phone()?->e164);
        $this->assertSame('branch@example.com', $branch->email()?->value);
        $this->assertSame(['King Road'], $branch->addressLines());
        $this->assertTrue($branch->isDefault());
        $this->assertTrue($branch->schedule()->isOpenOnDayAt(DayOfWeek::Monday, TimeOfDay::fromString('09:00')));
    }

    public function testTimestampsAreReadAsUtc(): void
    {
        $branch = $this->mapper->toEntity($this->minimalRow(['created_at' => '2026-08-01 10:00:00']));

        $this->assertSame('UTC', $branch->createdAt()->getTimezone()->getName());
        $this->assertSame('2026-08-01 10:00', $branch->createdAt()->format('Y-m-d H:i'));
    }

    public function testRoundTripsThroughRowAndBack(): void
    {
        $original = Branch::reconstitute(
            id: BranchId::fromInt(7),
            slug: Slug::fromString('main'),
            name: 'Main Branch',
            status: BranchStatus::Inactive,
            timezone: Timezone::fromString('Europe/London'),
            currency: Currency::fromCode('GBP'),
            schedule: WeeklySchedule::sameHoursOn([DayOfWeek::Monday], OperatingHours::fromStrings('09:00', '17:00')),
            phone: PhoneNumber::fromInput('+441234567890'),
            email: EmailAddress::fromString('a@b.com'),
            addressLines: ['Line 1', 'Line 2'],
            city: 'London',
            countryCode: 'GB',
            isDefault: false,
            createdAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
            updatedAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
        );

        $row       = $this->mapper->toRow($original);
        $row['id'] = 7; // toRow omits the id; hydration needs it.

        $restored = $this->mapper->toEntity($row);

        $this->assertSame($original->slug()->value, $restored->slug()->value);
        $this->assertSame($original->currency()->code, $restored->currency()->code);
        $this->assertSame($original->status(), $restored->status());
        $this->assertSame(['Line 1', 'Line 2'], $restored->addressLines());
        $this->assertTrue($original->schedule()->equals($restored->schedule()));
    }

    public function testToRowOmitsTheIdentifier(): void
    {
        $row = $this->mapper->toRow($this->sampleBranch());

        $this->assertArrayNotHasKey('id', $row, 'id is generated on insert, never written.');
    }

    public function testUpdateRowOmitsCreatedAt(): void
    {
        $row = $this->mapper->toUpdateRow($this->sampleBranch());

        $this->assertArrayNotHasKey('created_at', $row, 'created_at must never change after insert.');
        $this->assertArrayHasKey('updated_at', $row);
    }

    public function testFormatArraysMatchTheirRowLengths(): void
    {
        $branch = $this->sampleBranch();

        $this->assertCount(
            count($this->mapper->toRow($branch)),
            $this->mapper->rowFormats(),
            'A format/column count mismatch makes wpdb bind the wrong types.'
        );

        $this->assertCount(
            count($this->mapper->toUpdateRow($branch)),
            $this->mapper->updateFormats(),
        );
    }

    public function testMalformedStoredPhoneDoesNotBreakHydration(): void
    {
        // A bad phone must not make the whole branch unloadable.
        $branch = $this->mapper->toEntity($this->minimalRow(['phone' => 'not-a-number']));

        $this->assertNull($branch->phone());
    }

    public function testUnknownStatusFallsBackToInactive(): void
    {
        $branch = $this->mapper->toEntity($this->minimalRow(['status' => 'bogus']));

        $this->assertSame(BranchStatus::Inactive, $branch->status());
    }

    private function sampleBranch(): Branch
    {
        return Branch::reconstitute(
            id: BranchId::fromInt(1),
            slug: Slug::fromString('main'),
            name: 'Main',
            status: BranchStatus::Active,
            timezone: Timezone::utc(),
            currency: Currency::fromCode('USD'),
            schedule: WeeklySchedule::closed(),
            phone: null,
            email: null,
            addressLines: [],
            city: null,
            countryCode: null,
            isDefault: true,
            createdAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
            updatedAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function minimalRow(array $overrides = []): array
    {
        return array_merge([
            'id'              => '1',
            'slug'            => 'main',
            'name'            => 'Main',
            'status'          => 'active',
            'timezone'        => 'UTC',
            'currency'        => 'USD',
            'operating_hours' => null,
            'phone'           => null,
            'email'           => null,
            'address_line_1'  => null,
            'address_line_2'  => null,
            'city'            => null,
            'country_code'    => null,
            'is_default'      => '0',
            'created_at'      => '2026-08-01 10:00:00',
            'updated_at'      => '2026-08-01 10:00:00',
        ], $overrides);
    }
}
