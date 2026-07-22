<?php

declare(strict_types=1);

namespace AutoWash\Manager\Tests\Unit\Domain\Shared;

use AutoWash\Manager\Domain\Shared\Exception\InvalidValueException;
use AutoWash\Manager\Domain\Shared\PhoneNumber;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AutoWash\Manager\Domain\Shared\PhoneNumber
 */
final class PhoneNumberTest extends TestCase
{
    /**
     * The core requirement: every form a person might type for the same number
     * must normalise to one identical stored value. Failure here creates
     * duplicate customer records with split service histories.
     *
     * @dataProvider equivalentInputProvider
     */
    public function testEquivalentInputsNormaliseIdentically(string $input): void
    {
        $this->assertSame(
            '+966501234567',
            PhoneNumber::fromInput($input, '966')->e164
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function equivalentInputProvider(): iterable
    {
        yield 'already e164'         => ['+966501234567'];
        yield 'international prefix' => ['00966501234567'];
        yield 'national with zero'   => ['0501234567'];
        yield 'spaces'               => ['+966 50 123 4567'];
        yield 'dashes'               => ['+966-50-123-4567'];
        yield 'parentheses'          => ['+966 (50) 123-4567'];
        yield 'dots'                 => ['+966.50.123.4567'];
        yield 'slashes'              => ['+966/50/123/4567'];
        yield 'national spaced'      => ['050 123 4567'];
        yield 'leading trailing ws'  => ['  +966501234567  '];
    }

    public function testDifferentCountriesStayDistinct(): void
    {
        $saudi = PhoneNumber::fromInput('0501234567', '966');
        $uk    = PhoneNumber::fromInput('0501234567', '44');

        $this->assertNotSame($saudi->e164, $uk->e164);
        $this->assertFalse($saudi->equals($uk));
    }

    public function testDigitsOmitsThePlusForChatLinks(): void
    {
        // wa.me and click-to-chat URLs take the number without a leading plus.
        $this->assertSame('966501234567', PhoneNumber::fromInput('+966501234567')->digits());
    }

    public function testNationalFormatWithoutDefaultCountryIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessageMatches('/no default country calling code/');

        PhoneNumber::fromInput('0501234567');
    }

    public function testInternationalInputNeedsNoDefaultCountry(): void
    {
        $this->assertSame('+14155552671', PhoneNumber::fromInput('+1 415 555 2671')->e164);
    }

    /**
     * @dataProvider invalidInputProvider
     */
    public function testInvalidInputIsRejected(string $input, string $defaultCode): void
    {
        $this->expectException(InvalidValueException::class);

        PhoneNumber::fromInput($input, $defaultCode);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidInputProvider(): iterable
    {
        yield 'empty'              => ['', '966'];
        yield 'whitespace only'    => ['   ', '966'];
        yield 'punctuation only'   => ['---', '966'];
        yield 'letters'            => ['+96650ABC4567', '966'];
        yield 'too short'          => ['+1234567', ''];
        yield 'too long'           => ['+1234567890123456', ''];
        yield 'leading zero code'  => ['+0501234567', ''];
        yield 'bad default code'   => ['0501234567', '0966'];
        yield 'non numeric default' => ['0501234567', 'abc'];
    }

    public function testBoundaryLengthsAreAccepted(): void
    {
        // E.164 permits 8 to 15 digits.
        $this->assertSame('+12345678', PhoneNumber::fromInput('+12345678')->e164);
        $this->assertSame('+123456789012345', PhoneNumber::fromInput('+123456789012345')->e164);
    }

    public function testEqualityIsByNormalisedValue(): void
    {
        $this->assertTrue(
            PhoneNumber::fromInput('0501234567', '966')
                ->equals(PhoneNumber::fromInput('+966 50 123 4567'))
        );
    }

    public function testStringConversionReturnsE164(): void
    {
        $this->assertSame('+966501234567', (string) PhoneNumber::fromInput('+966501234567'));
    }
}
