<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Infrastructure\Persistence\Customer;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerStatus;
use AutoWashManager\Domain\Customer\CustomerType;
use AutoWashManager\Domain\Customer\Name\BusinessName;
use AutoWashManager\Domain\Customer\Name\PersonName;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Infrastructure\Persistence\Customer\CustomerMapper;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWashManager\Infrastructure\Persistence\Customer\CustomerMapper
 */
final class CustomerMapperTest extends TestCase
{
    private CustomerMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new CustomerMapper();
    }

    public function testHydratesAnIndividualFromAnAllStringRow(): void
    {
        $customer = $this->mapper->toEntity($this->row());

        $this->assertSame(42, $customer->requireId()->toInt());
        $this->assertSame(1, $customer->branchId()->toInt());
        $this->assertSame(CustomerType::Individual, $customer->type());
        $this->assertInstanceOf(PersonName::class, $customer->name());
        $this->assertSame('Layla Al-Rawdah', $customer->name()->displayName());
        $this->assertSame('+966501234567', $customer->phone()->e164);
        $this->assertTrue($customer->hasMarketingConsent());
    }

    public function testHydratesABusinessIntoABusinessName(): void
    {
        $customer = $this->mapper->toEntity($this->row([
            'type'         => 'business',
            'company_name' => 'Al-Salam Logistics',
            'display_name' => 'Al-Salam Logistics',
            'first_name'   => null,
            'last_name'    => null,
        ]));

        $this->assertInstanceOf(BusinessName::class, $customer->name());
        $this->assertSame('Al-Salam Logistics', $customer->name()->displayName());
    }

    public function testTimestampsAreReadAsUtc(): void
    {
        $customer = $this->mapper->toEntity($this->row(['created_at' => '2026-08-01 09:30:00']));

        $this->assertSame('UTC', $customer->createdAt()->getTimezone()->getName());
        $this->assertSame('2026-08-01 09:30', $customer->createdAt()->format('Y-m-d H:i'));
    }

    public function testRoundTripsAnIndividual(): void
    {
        $original = $this->individual();

        $row       = $this->mapper->toRow($original);
        $row['id'] = 7;

        $restored = $this->mapper->toEntity($row);

        $this->assertTrue($original->name()->equals($restored->name()));
        $this->assertSame($original->phone()->e164, $restored->phone()->e164);
        $this->assertSame($original->status(), $restored->status());
    }

    public function testRoundTripsABusiness(): void
    {
        $original = Customer::reconstitute(
            id: CustomerId::fromInt(9),
            branchId: BranchId::fromInt(2),
            name: BusinessName::of('Gulf Fleet Services'),
            phone: PhoneNumber::fromInput('+966500000000'),
            email: null,
            status: CustomerStatus::Active,
            notes: null,
            marketingConsent: false,
            preferredLanguage: null,
            createdAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
            updatedAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
        );

        $row       = $this->mapper->toRow($original);
        $row['id'] = 9;

        $restored = $this->mapper->toEntity($row);

        $this->assertInstanceOf(BusinessName::class, $restored->name());
        $this->assertTrue($original->name()->equals($restored->name()));
    }

    public function testToRowStoresTheDenormalisedDisplayName(): void
    {
        $row = $this->mapper->toRow($this->individual());

        $this->assertSame('Layla Al-Rawdah', $row['display_name']);
        $this->assertSame('Layla', $row['first_name']);
        $this->assertNull($row['company_name']);
    }

    public function testToRowOmitsIdAndUpdateRowOmitsCreatedAt(): void
    {
        $customer = $this->individual();

        $this->assertArrayNotHasKey('id', $this->mapper->toRow($customer));

        $updateRow = $this->mapper->toUpdateRow($customer);
        $this->assertArrayNotHasKey('created_at', $updateRow);
        $this->assertArrayHasKey('updated_at', $updateRow);
    }

    public function testFormatArraysMatchRowLengths(): void
    {
        $customer = $this->individual();

        $this->assertCount(count($this->mapper->toRow($customer)), $this->mapper->rowFormats());
        $this->assertCount(count($this->mapper->toUpdateRow($customer)), $this->mapper->updateFormats());
    }

    public function testUnknownStatusFallsBackToInactive(): void
    {
        $customer = $this->mapper->toEntity($this->row(['status' => 'bogus']));

        $this->assertSame(CustomerStatus::Inactive, $customer->status());
    }

    private function individual(): Customer
    {
        return Customer::reconstitute(
            id: CustomerId::fromInt(7),
            branchId: BranchId::fromInt(1),
            name: PersonName::of('Layla', 'Al-Rawdah'),
            phone: PhoneNumber::fromInput('+966501234567'),
            email: null,
            status: CustomerStatus::Active,
            notes: null,
            marketingConsent: false,
            preferredLanguage: null,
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
            'id'                 => '42',
            'branch_id'          => '1',
            'type'               => 'individual',
            'display_name'       => 'Layla Al-Rawdah',
            'first_name'         => 'Layla',
            'last_name'          => 'Al-Rawdah',
            'company_name'       => null,
            'phone'              => '+966501234567',
            'email'              => null,
            'status'             => 'active',
            'notes'              => null,
            'marketing_consent'  => '1',
            'preferred_language' => 'ar',
            'created_at'         => '2026-08-01 10:00:00',
            'updated_at'         => '2026-08-01 10:00:00',
        ], $overrides);
    }
}
