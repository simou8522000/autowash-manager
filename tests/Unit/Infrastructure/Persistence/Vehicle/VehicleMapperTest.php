<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Infrastructure\Persistence\Vehicle;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleStatus;
use AutoWashManager\Domain\Vehicle\VehicleType;
use AutoWashManager\Infrastructure\Persistence\Vehicle\VehicleMapper;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWashManager\Infrastructure\Persistence\Vehicle\VehicleMapper
 */
final class VehicleMapperTest extends TestCase
{
    private VehicleMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new VehicleMapper();
    }

    public function testHydratesFromAnAllStringRow(): void
    {
        $vehicle = $this->mapper->toEntity($this->row());

        $this->assertSame(42, $vehicle->requireId()->toInt());
        $this->assertSame(1, $vehicle->branchId()->toInt());
        $this->assertSame(10, $vehicle->customerId()->toInt());
        $this->assertSame('ABC1234', $vehicle->plate()->comparable());
        $this->assertSame('ABC 1234', $vehicle->plate()->display());
        $this->assertSame(VehicleType::Suv, $vehicle->type());
        $this->assertSame('JH4KU2', $vehicle->vin());
        $this->assertSame('Toyota', $vehicle->make());
        $this->assertSame(2024, $vehicle->modelYear());
    }

    public function testTimestampsAreReadAsUtc(): void
    {
        $vehicle = $this->mapper->toEntity($this->row(['created_at' => '2026-08-01 09:30:00']));

        $this->assertSame('UTC', $vehicle->createdAt()->getTimezone()->getName());
        $this->assertSame('2026-08-01 09:30', $vehicle->createdAt()->format('Y-m-d H:i'));
    }

    public function testRoundTrip(): void
    {
        $original = $this->sample();

        $row       = $this->mapper->toRow($original);
        $row['id'] = 7;

        $restored = $this->mapper->toEntity($row);

        $this->assertTrue($original->plate()->equals($restored->plate()));
        $this->assertSame($original->type(), $restored->type());
        $this->assertSame($original->make(), $restored->make());
        $this->assertSame($original->modelYear(), $restored->modelYear());
        $this->assertSame($original->status(), $restored->status());
    }

    public function testToRowStoresBothPlateForms(): void
    {
        $row = $this->mapper->toRow($this->sample());

        $this->assertSame('ABC 1234', $row['plate_display']);
        $this->assertSame('ABC1234', $row['plate_comparable']);
    }

    public function testToRowOmitsIdAndUpdateRowOmitsCreatedAt(): void
    {
        $vehicle = $this->sample();

        $this->assertArrayNotHasKey('id', $this->mapper->toRow($vehicle));

        $updateRow = $this->mapper->toUpdateRow($vehicle);
        $this->assertArrayNotHasKey('created_at', $updateRow);
        $this->assertArrayHasKey('updated_at', $updateRow);
    }

    public function testFormatArraysMatchRowLengths(): void
    {
        $vehicle = $this->sample();

        $this->assertCount(count($this->mapper->toRow($vehicle)), $this->mapper->rowFormats());
        $this->assertCount(count($this->mapper->toUpdateRow($vehicle)), $this->mapper->updateFormats());
    }

    public function testUnknownStatusFallsBackToInactive(): void
    {
        $vehicle = $this->mapper->toEntity($this->row(['status' => 'bogus']));

        $this->assertSame(VehicleStatus::Inactive, $vehicle->status());
    }

    public function testNullOptionalColumnsHydrateAsNull(): void
    {
        $vehicle = $this->mapper->toEntity($this->row([
            'vin'        => null,
            'make'       => null,
            'model'      => null,
            'model_year' => null,
            'color'      => null,
        ]));

        $this->assertNull($vehicle->vin());
        $this->assertNull($vehicle->make());
        $this->assertNull($vehicle->modelYear());
    }

    private function sample(): Vehicle
    {
        return Vehicle::reconstitute(
            id: VehicleId::fromInt(7),
            branchId: BranchId::fromInt(1),
            customerId: CustomerId::fromInt(10),
            plate: PlateNumber::fromString('ABC 1234'),
            type: VehicleType::Suv,
            vin: 'JH4KU2',
            make: 'Toyota',
            model: 'Land Cruiser',
            modelYear: 2024,
            color: 'White',
            status: VehicleStatus::Active,
            notes: null,
            createdAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
            updatedAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'id'               => '42',
            'branch_id'        => '1',
            'customer_id'      => '10',
            'plate_display'    => 'ABC 1234',
            'plate_comparable' => 'ABC1234',
            'type'             => 'suv',
            'vin'              => 'JH4KU2',
            'make'             => 'Toyota',
            'model'            => 'Land Cruiser',
            'model_year'       => '2024',
            'color'            => 'White',
            'status'           => 'active',
            'notes'            => null,
            'created_at'       => '2026-08-01 10:00:00',
            'updated_at'       => '2026-08-01 10:00:00',
        ], $overrides);
    }
}
