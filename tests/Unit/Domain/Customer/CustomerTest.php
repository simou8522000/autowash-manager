<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Customer;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerStatus;
use AutoWashManager\Domain\Customer\CustomerType;
use AutoWashManager\Domain\Customer\Event\CustomerActivated;
use AutoWashManager\Domain\Customer\Event\CustomerCreated;
use AutoWashManager\Domain\Customer\Event\CustomerDeactivated;
use AutoWashManager\Domain\Customer\Event\CustomerUpdated;
use AutoWashManager\Domain\Customer\Name\BusinessName;
use AutoWashManager\Domain\Customer\Name\PersonName;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PhoneNumber;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWashManager\Domain\Customer\Customer
 * @covers \AutoWashManager\Domain\Customer\CustomerStatus
 */
final class CustomerTest extends TestCase
{
    private function phone(string $input = '0501234567'): PhoneNumber
    {
        return PhoneNumber::fromInput($input, '966');
    }

    private function newCustomer(): Customer
    {
        return Customer::create(
            branchId: BranchId::fromInt(1),
            name: PersonName::of('Layla', 'Al-Rawdah'),
            phone: $this->phone(),
        );
    }

    // ---------------------------------------------------------------------
    // Creation
    // ---------------------------------------------------------------------

    public function testANewCustomerIsActiveAndUnpersisted(): void
    {
        $customer = $this->newCustomer();

        $this->assertTrue($customer->isActive());
        $this->assertFalse($customer->isPersisted());
        $this->assertSame(CustomerType::Individual, $customer->type());
        $this->assertSame('Layla Al-Rawdah', $customer->name()->displayName());
    }

    public function testCreationRecordsACustomerCreatedEventWithoutPii(): void
    {
        $events = $this->newCustomer()->releaseEvents();

        $this->assertCount(1, $events);
        $created = $events[0];
        $this->assertInstanceOf(CustomerCreated::class, $created);

        // The payload identifies the record and its type, and carries no PII.
        $payload = $created->payload();
        $this->assertSame(['customer_id', 'branch_id', 'type'], array_keys($payload));
        $this->assertArrayNotHasKey('phone', $payload);
    }

    public function testCreatedEventGetsTheIdOnceAssigned(): void
    {
        $customer = $this->newCustomer();
        $customer->assignId(CustomerId::fromInt(42));

        $created = $customer->releaseEvents()[0];
        $this->assertInstanceOf(CustomerCreated::class, $created);
        $this->assertSame(42, $created->customerId);
    }

    public function testABusinessCustomerCarriesItsType(): void
    {
        $customer = Customer::create(
            BranchId::fromInt(1),
            BusinessName::of('Al-Salam Logistics'),
            $this->phone(),
        );

        $this->assertSame(CustomerType::Business, $customer->type());
        $this->assertSame('Al-Salam Logistics', $customer->name()->displayName());
    }

    // ---------------------------------------------------------------------
    // Identity
    // ---------------------------------------------------------------------

    public function testAssigningIdTwiceIsRejected(): void
    {
        $customer = $this->newCustomer();
        $customer->assignId(CustomerId::fromInt(1));

        $this->expectException(InvalidValueException::class);
        $customer->assignId(CustomerId::fromInt(2));
    }

    public function testRequireIdThrowsBeforePersistence(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->newCustomer()->requireId();
    }

    public function testBranchIsImmutable(): void
    {
        // There is deliberately no changeBranch() method; a customer belongs to
        // one branch for life. This test documents that intent by asserting the
        // branch is fixed at creation.
        $customer = $this->newCustomer();

        $this->assertSame(1, $customer->branchId()->toInt());
        $this->assertFalse(method_exists($customer, 'changeBranch'));
    }

    // ---------------------------------------------------------------------
    // Lifecycle
    // ---------------------------------------------------------------------

    public function testDeactivationChangesStatusAndRecordsEvent(): void
    {
        $customer = $this->persistedCustomer();

        $customer->deactivate();

        $this->assertSame(CustomerStatus::Inactive, $customer->status());
        $this->assertFalse($customer->canMakeBookings());
        $events = $customer->releaseEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(CustomerDeactivated::class, $events[0]);
    }

    public function testReactivationRecordsActivatedEvent(): void
    {
        $customer = $this->persistedCustomer();
        $customer->deactivate();
        $customer->releaseEvents();

        $customer->activate();

        $this->assertTrue($customer->isActive());
        $this->assertInstanceOf(CustomerActivated::class, $customer->releaseEvents()[0]);
    }

    public function testDeactivationIsIdempotent(): void
    {
        $customer = $this->persistedCustomer();
        $customer->deactivate();
        $customer->releaseEvents();

        $customer->deactivate();

        $this->assertSame([], $customer->releaseEvents());
    }

    // ---------------------------------------------------------------------
    // Mutation and events
    // ---------------------------------------------------------------------

    public function testChangingPhoneRecordsAnUpdate(): void
    {
        $customer = $this->persistedCustomer();

        $customer->changePhone($this->phone('0555555555'));

        $this->assertSame('+966555555555', $customer->phone()->e164);
        $event = $customer->releaseEvents()[0];
        $this->assertInstanceOf(CustomerUpdated::class, $event);
        $this->assertTrue($event->changed('phone'));
    }

    public function testChangingNameToADifferentTypeReportsBothFields(): void
    {
        $customer = $this->persistedCustomer();

        $customer->changeName(BusinessName::of('Layla Trading Co'));

        $event = $customer->releaseEvents()[0];
        $this->assertInstanceOf(CustomerUpdated::class, $event);
        $this->assertTrue($event->changed('name'));
        $this->assertTrue($event->changed('type'));
    }

    public function testMultipleChangesCoalesceIntoOneEvent(): void
    {
        $customer = $this->persistedCustomer();

        $customer->changeEmail(EmailAddress::fromString('l@example.com'));
        $customer->setMarketingConsent(true);
        $customer->changeNotes('VIP — prefers hand wash');

        $events = $customer->releaseEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(CustomerUpdated::class, $events[0]);
        $this->assertTrue($events[0]->changed('email'));
        $this->assertTrue($events[0]->changed('marketing_consent'));
        $this->assertTrue($events[0]->changed('notes'));
    }

    public function testNoOpChangesRecordNothing(): void
    {
        $customer = $this->persistedCustomer();

        $customer->changeName(PersonName::of('Layla', 'Al-Rawdah')); // same
        $customer->setMarketingConsent(false); // already false
        $customer->changeEmail(null); // already null

        $this->assertSame([], $customer->releaseEvents());
    }

    public function testMarketingConsentIsRecorded(): void
    {
        $customer = $this->persistedCustomer();

        $this->assertFalse($customer->hasMarketingConsent());
        $customer->setMarketingConsent(true);
        $this->assertTrue($customer->hasMarketingConsent());
    }

    public function testNotesAreTrimmedAndEmptyBecomesNull(): void
    {
        $customer = $this->persistedCustomer();

        $customer->changeNotes('   ');
        $this->assertNull($customer->notes());
    }

    public function testPreferredLanguageIsLowercased(): void
    {
        $customer = $this->persistedCustomer();

        $customer->changePreferredLanguage('AR');
        $this->assertSame('ar', $customer->preferredLanguage());
    }

    // ---------------------------------------------------------------------
    // UTC timestamps
    // ---------------------------------------------------------------------

    public function testTimestampsAreStoredUtc(): void
    {
        $riyadh = new DateTimeImmutable('2026-08-03 15:00', new DateTimeZone('Asia/Riyadh'));

        $customer = Customer::create(
            BranchId::fromInt(1),
            PersonName::of('A'),
            $this->phone(),
            now: $riyadh,
        );

        $this->assertSame('UTC', $customer->createdAt()->getTimezone()->getName());
        $this->assertSame('12:00', $customer->createdAt()->format('H:i'));
    }

    public function testReconstituteRecordsNoEvents(): void
    {
        $customer = Customer::reconstitute(
            id: CustomerId::fromInt(5),
            branchId: BranchId::fromInt(1),
            name: PersonName::of('Layla', 'Al-Rawdah'),
            phone: $this->phone(),
            email: null,
            status: CustomerStatus::Active,
            notes: null,
            marketingConsent: false,
            preferredLanguage: null,
            createdAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
            updatedAt: new DateTimeImmutable('2026-08-01 10:00', new DateTimeZone('UTC')),
        );

        $this->assertFalse($customer->hasRecordedEvents());
        $this->assertTrue($customer->isPersisted());
    }

    private function persistedCustomer(): Customer
    {
        $customer = $this->newCustomer();
        $customer->assignId(CustomerId::fromInt(5));
        $customer->releaseEvents();

        return $customer;
    }
}
