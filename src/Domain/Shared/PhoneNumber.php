<?php

declare(strict_types=1);

namespace AutoWash\Manager\Domain\Shared;

use AutoWash\Manager\Domain\Shared\Exception\InvalidValueException;

/**
 * A telephone number, stored in E.164 form.
 *
 * E.164 is `+` followed by 8–15 digits, with no spaces, punctuation or leading
 * zeros. Storing this canonical form rather than whatever the operator typed
 * matters for two concrete reasons:
 *
 * 1. The phone number is the customer's identity at the counter. "0501234567",
 *    "050 123 4567" and "+966 50 123 4567" are the same person, and a lookup
 *    that fails to match them creates a duplicate customer record with a split
 *    service history.
 * 2. The WhatsApp Cloud API requires E.164. Normalising at the boundary means
 *    Phase 7 has nothing to clean up.
 *
 * SCOPE, STATED HONESTLY (ADR-013). This validates *structure*, not
 * *assignment*. It confirms the number is shaped like a real E.164 number of
 * plausible length; it does not know that a given prefix is an unallocated range
 * in a particular country. Full per-country validation needs libphonenumber and
 * its ~10MB of metadata, which was weighed and declined. The practical
 * consequence is bounded: an unassigned-but-well-formed number is accepted here
 * and fails at delivery, where the notification channel reports it (§13.4).
 */
final readonly class PhoneNumber
{
    private const MIN_DIGITS = 8;
    private const MAX_DIGITS = 15;

    private function __construct(
        public string $e164,
    ) {
    }

    /**
     * Normalises operator input into E.164.
     *
     * Handles the forms people actually type:
     *
     *   "+966501234567"    already E.164
     *   "00966501234567"   international prefix, common across Europe and MENA
     *   "0501234567"       national form with trunk zero, needs a default code
     *   "050 123-4567"     punctuation and spacing
     *
     * @param string $input             Raw input, in any of the above forms.
     * @param string $defaultCallingCode Country calling code without '+' (for
     *                                   example '966'), used only when the input
     *                                   carries no international prefix.
     *
     * @throws InvalidValueException
     */
    public static function fromInput(string $input, string $defaultCallingCode = ''): self
    {
        $raw = trim($input);

        if ('' === $raw) {
            throw InvalidValueException::because('Phone number', 'must not be empty');
        }

        // Strip everything a human might add for readability.
        $cleaned = preg_replace('/[\s\-().\/]+/', '', $raw) ?? '';

        if ('' === $cleaned) {
            throw InvalidValueException::because('Phone number', 'contains no digits', $input);
        }

        $digits = self::resolveInternationalForm($cleaned, $defaultCallingCode, $input);

        if (preg_match('/^\d+$/', $digits) !== 1) {
            throw InvalidValueException::because(
                'Phone number',
                'must contain digits only after the country code',
                $input
            );
        }

        $length = strlen($digits);

        if ($length < self::MIN_DIGITS || $length > self::MAX_DIGITS) {
            throw InvalidValueException::because(
                'Phone number',
                sprintf(
                    'must be between %d and %d digits in international form, got %d',
                    self::MIN_DIGITS,
                    self::MAX_DIGITS,
                    $length
                ),
                $input
            );
        }

        if (str_starts_with($digits, '0')) {
            throw InvalidValueException::because(
                'Phone number',
                'country code must not start with zero',
                $input
            );
        }

        return new self('+' . $digits);
    }

    /**
     * Reduces the cleaned input to bare international digits, without the '+'.
     *
     * @throws InvalidValueException
     */
    private static function resolveInternationalForm(
        string $cleaned,
        string $defaultCallingCode,
        string $original
    ): string {
        // Already international.
        if (str_starts_with($cleaned, '+')) {
            return substr($cleaned, 1);
        }

        // '00' is the international access prefix in much of the world.
        if (str_starts_with($cleaned, '00')) {
            return substr($cleaned, 2);
        }

        $code = ltrim(trim($defaultCallingCode), '+');

        if ('' === $code) {
            throw InvalidValueException::because(
                'Phone number',
                'is in national format but no default country calling code is configured. '
                . 'Enter it in international form (+…) or set a default country.',
                $original
            );
        }

        if (preg_match('/^[1-9]\d{0,3}$/', $code) !== 1) {
            throw InvalidValueException::because(
                'Default country calling code',
                'must be 1 to 4 digits and must not start with zero',
                $defaultCallingCode
            );
        }

        // A national number carries a trunk prefix '0' that the country code replaces.
        return $code . ltrim($cleaned, '0');
    }

    /**
     * The digits after the '+', for building wa.me and click-to-chat links,
     * which take the number without a leading plus.
     */
    public function digits(): string
    {
        return substr($this->e164, 1);
    }

    /**
     * The country calling code cannot be recovered unambiguously without a
     * prefix table, so this returns the E.164 value. Presentation may format it
     * for display; Domain does not.
     */
    public function __toString(): string
    {
        return $this->e164;
    }

    public function equals(self $other): bool
    {
        return $this->e164 === $other->e164;
    }
}
