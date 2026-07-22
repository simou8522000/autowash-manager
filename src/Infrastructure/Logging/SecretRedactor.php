<?php

declare(strict_types=1);

namespace AutoWash\Manager\Infrastructure\Logging;

/**
 * Strips credentials and sensitive values from log context before storage.
 *
 * This runs on every record, unconditionally. The threat is not a malicious
 * developer but an ordinary one: passing an entire API response or request
 * payload into context is a natural debugging reflex, and that payload may
 * carry a bearer token or a card number. Once written to `autowash_logs`, it can be
 * exported by an operator and emailed to support in plain text.
 *
 * Matching is on key name, case-insensitively and by substring, so `api_key`,
 * `stripe_secret_key` and `Authorization` are all caught. Redaction is applied
 * recursively through nested arrays.
 */
final class SecretRedactor
{
    public const REDACTED = '[redacted]';

    /**
     * Key fragments that mark a value as sensitive.
     *
     * @var list<string>
     */
    private const SENSITIVE_KEY_FRAGMENTS = [
        'password',
        'passwd',
        'secret',
        'token',
        'api_key',
        'apikey',
        'access_key',
        'private_key',
        'authorization',
        'auth',
        'credential',
        'signature',
        'nonce',
        'session',
        'cookie',
        'card_number',
        'cardnumber',
        'cvv',
        'cvc',
        'iban',
        'ssn',
    ];

    /**
     * Maximum nesting depth. Guards against a recursive structure producing
     * unbounded recursion.
     */
    private const MAX_DEPTH = 8;

    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    public function redact(array $context, int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return ['_truncated' => 'maximum context depth exceeded'];
        }

        $result = [];

        foreach ($context as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $result[$key] = self::REDACTED;

                continue;
            }

            if (is_array($value)) {
                /** @var array<string, mixed> $value */
                $result[$key] = $this->redact($value, $depth + 1);

                continue;
            }

            $result[$key] = $this->normaliseValue($value);
        }

        return $result;
    }

    private function isSensitiveKey(string $key): bool
    {
        $needle = strtolower($key);

        foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
            if (str_contains($needle, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reduces a value to something safely storable.
     *
     * Objects and resources are described rather than serialised: serialising an
     * arbitrary object into a log column risks both unbounded size and the
     * accidental capture of properties holding credentials.
     */
    private function normaliseValue(mixed $value): mixed
    {
        if (is_scalar($value) || null === $value) {
            return $value;
        }

        if ($value instanceof \Throwable) {
            return [
                'exception' => $value::class,
                'message'   => $value->getMessage(),
                'file'      => $value->getFile(),
                'line'      => $value->getLine(),
            ];
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DATE_ATOM);
        }

        if (is_object($value)) {
            return method_exists($value, '__toString')
                ? (string) $value
                : '[object ' . $value::class . ']';
        }

        return '[' . gettype($value) . ']';
    }
}
