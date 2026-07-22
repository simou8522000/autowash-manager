<?php

declare(strict_types=1);

namespace AutoWash\Manager\Tests\Unit\Infrastructure\Logging;

use AutoWash\Manager\Infrastructure\Logging\SecretRedactor;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @covers \AutoWash\Manager\Infrastructure\Logging\SecretRedactor
 */
final class SecretRedactorTest extends TestCase
{
    private SecretRedactor $redactor;

    protected function setUp(): void
    {
        $this->redactor = new SecretRedactor();
    }

    /**
     * @dataProvider sensitiveKeyProvider
     */
    public function testSensitiveKeysAreRedacted(string $key): void
    {
        $result = $this->redactor->redact([$key => 'super-secret-value']);

        $this->assertSame(SecretRedactor::REDACTED, $result[$key]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sensitiveKeyProvider(): iterable
    {
        yield 'password'            => ['password'];
        yield 'api key'             => ['api_key'];
        yield 'prefixed secret'     => ['stripe_secret_key'];
        yield 'bearer token'        => ['access_token'];
        yield 'capitalised header'  => ['Authorization'];
        yield 'mixed case'          => ['ApiKey'];
        yield 'card number'         => ['card_number'];
        yield 'cvv'                 => ['cvv'];
        yield 'nonce'               => ['wp_nonce'];
    }

    public function testOrdinaryKeysSurvive(): void
    {
        $result = $this->redactor->redact([
            'booking_id' => 42,
            'branch_id'  => 1,
            'status'     => 'confirmed',
        ]);

        $this->assertSame(42, $result['booking_id']);
        $this->assertSame(1, $result['branch_id']);
        $this->assertSame('confirmed', $result['status']);
    }

    public function testRedactionReachesNestedArrays(): void
    {
        $result = $this->redactor->redact([
            'request' => [
                'headers' => ['authorization' => 'Bearer abc123'],
                'body'    => ['booking_id' => 7],
            ],
        ]);

        $this->assertSame(SecretRedactor::REDACTED, $result['request']['headers']['authorization']);
        $this->assertSame(7, $result['request']['body']['booking_id']);
    }

    public function testThrowablesAreReducedToSafeMetadata(): void
    {
        $result = $this->redactor->redact(['error' => new RuntimeException('went wrong')]);

        $this->assertIsArray($result['error']);
        $this->assertSame(RuntimeException::class, $result['error']['exception']);
        $this->assertSame('went wrong', $result['error']['message']);
    }

    /**
     * Serialising an arbitrary object into a log column risks unbounded size and
     * the accidental capture of properties holding credentials.
     */
    public function testObjectsAreDescribedRatherThanSerialised(): void
    {
        $result = $this->redactor->redact(['thing' => new \stdClass()]);

        $this->assertSame('[object stdClass]', $result['thing']);
    }

    public function testStringableObjectsAreCast(): void
    {
        $stringable = new class {
            public function __toString(): string
            {
                return 'rendered';
            }
        };

        $result = $this->redactor->redact(['thing' => $stringable]);

        $this->assertSame('rendered', $result['thing']);
    }

    public function testExcessiveNestingIsTruncatedRatherThanRecursingForever(): void
    {
        $deep = ['level' => 'bottom'];

        for ($i = 0; $i < 20; ++$i) {
            $deep = ['nested' => $deep];
        }

        $result = $this->redactor->redact($deep);

        $this->assertNotEmpty($result, 'Deep structures must be truncated, not fatal.');
    }

    public function testEmptyContextIsHandled(): void
    {
        $this->assertSame([], $this->redactor->redact([]));
    }
}
