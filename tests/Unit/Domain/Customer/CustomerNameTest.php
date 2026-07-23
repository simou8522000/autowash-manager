<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Customer;

use AutoWashManager\Domain\Customer\CustomerType;
use AutoWashManager\Domain\Customer\Name\BusinessName;
use AutoWashManager\Domain\Customer\Name\PersonName;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWashManager\Domain\Customer\Name\PersonName
 * @covers \AutoWashManager\Domain\Customer\Name\BusinessName
 */
final class CustomerNameTest extends TestCase
{
    // ---------------------------------------------------------------------
    // PersonName
    // ---------------------------------------------------------------------

    public function testPersonNameJoinsFirstAndLast(): void
    {
        $name = PersonName::of('Layla', 'Al-Rawdah');

        $this->assertSame('Layla Al-Rawdah', $name->displayName());
        $this->assertSame(CustomerType::Individual, $name->type());
    }

    public function testPersonNameAcceptsAMononym(): void
    {
        // A customer who gives only one name must not be rejected at the counter.
        $name = PersonName::of('Prince');

        $this->assertSame('Prince', $name->displayName());
    }

    public function testPersonNameNormalisesWhitespace(): void
    {
        $name = PersonName::of('  Layla   ', '  Al-Rawdah ');

        $this->assertSame('Layla', $name->firstName);
        $this->assertSame('Al-Rawdah', $name->lastName);
    }

    public function testPersonNameRejectsEmptyFirstName(): void
    {
        $this->expectException(InvalidValueException::class);

        PersonName::of('   ', 'Al-Rawdah');
    }

    public function testPersonNameEquality(): void
    {
        $this->assertTrue(PersonName::of('A', 'B')->equals(PersonName::of('A', 'B')));
        $this->assertFalse(PersonName::of('A', 'B')->equals(PersonName::of('A', 'C')));
    }

    // ---------------------------------------------------------------------
    // BusinessName
    // ---------------------------------------------------------------------

    public function testBusinessNameUsesTheCompanyName(): void
    {
        $name = BusinessName::of('Al-Salam Logistics');

        $this->assertSame('Al-Salam Logistics', $name->displayName());
        $this->assertSame('Al-Salam Logistics', $name->companyName);
        $this->assertSame(CustomerType::Business, $name->type());
    }

    public function testBusinessNameRejectsEmpty(): void
    {
        $this->expectException(InvalidValueException::class);

        BusinessName::of('   ');
    }

    // ---------------------------------------------------------------------
    // Cross-type — the reason the abstraction exists
    // ---------------------------------------------------------------------

    public function testAPersonAndABusinessAreNeverEqualEvenWithTheSameDisplayName(): void
    {
        $person   = PersonName::of('Al-Salam Logistics');
        $business = BusinessName::of('Al-Salam Logistics');

        $this->assertSame($person->displayName(), $business->displayName());
        $this->assertFalse($person->equals($business));
        $this->assertFalse($business->equals($person));
        $this->assertNotSame($person->type(), $business->type());
    }
}
