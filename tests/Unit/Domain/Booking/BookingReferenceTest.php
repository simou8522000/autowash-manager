<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Booking;

use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWashManager\Domain\Booking\BookingReference
 */
final class BookingReferenceTest extends TestCase
{
    public function testAWellFormedReferenceIsAccepted(): void
    {
        $this->assertSame('BK-000123', BookingReference::fromString('BK-000123')->value);
    }

    public function testAReferenceIsUppercasedAndTrimmed(): void
    {
        // References are read aloud and typed back in; normalising means a
        // lookup cannot miss on case or a stray space.
        $this->assertSame('BK-7F3K9Q', BookingReference::fromString('  bk-7f3k9q  ')->value);
    }

    public function testAPurelyNumericReferenceIsAccepted(): void
    {
        $this->assertSame('000123', BookingReference::fromString('000123')->value);
    }

    public function testTheFormatIsNotConstrainedToASinglePrefix(): void
    {
        // The generator in Infrastructure owns the format; the value object only
        // guarantees the reference is structurally sound.
        $this->assertSame('W25-0007', BookingReference::fromString('W25-0007')->value);
    }

    /**
     * @dataProvider invalidReferences
     */
    public function testMalformedReferencesAreRejected(string $value): void
    {
        $this->expectException(InvalidValueException::class);

        BookingReference::fromString($value);
    }

    public function testTheShortestAllowedReferenceIsThreeCharacters(): void
    {
        $this->assertSame('BK1', BookingReference::fromString('BK1')->value);
    }

    public function testTheLongestAllowedReferenceIsThirtyTwoCharacters(): void
    {
        $value = str_repeat('A', 32);

        $this->assertSame($value, BookingReference::fromString($value)->value);
    }

    public function testEqualityIsByValue(): void
    {
        $a = BookingReference::fromString('BK-000123');
        $b = BookingReference::fromString('bk-000123');
        $c = BookingReference::fromString('BK-000124');

        $this->assertTrue($a->equals($b), 'Normalisation must make case irrelevant to equality.');
        $this->assertFalse($a->equals($c));
    }

    public function testItRendersAsItsValue(): void
    {
        $this->assertSame('BK-000123', (string) BookingReference::fromString('BK-000123'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidReferences(): iterable
    {
        yield 'empty'             => [''];
        yield 'blank'             => ['   '];
        yield 'too short'         => ['BK'];
        yield 'too long'          => [str_repeat('A', 33)];
        yield 'inner space'       => ['BK 000123'];
        yield 'underscore'        => ['BK_000123'];
        yield 'slash'             => ['BK/000123'];
        yield 'leading hyphen'    => ['-BK0123'];
        yield 'trailing hyphen'   => ['BK0123-'];
        yield 'only hyphens'      => ['---'];
        yield 'accented letter'   => ['BKÉ123'];
    }
}
