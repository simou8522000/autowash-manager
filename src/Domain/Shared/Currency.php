<?php

declare(strict_types=1);

namespace AutoWash\Manager\Domain\Shared;

use AutoWash\Manager\Domain\Shared\Exception\InvalidValueException;

/**
 * An ISO 4217 currency, with the exponent that defines its minor unit.
 *
 * The exponent is the load-bearing part and the reason this is a class rather
 * than a bare three-letter string. "Two decimal places" is a Western assumption
 * that is simply wrong for a large part of the world:
 *
 *   JPY, KRW  exponent 0  — 1000 yen is 1000 minor units, not 100000
 *   USD, EUR  exponent 2  — the familiar case
 *   KWD, BHD  exponent 3  — 1.500 dinar is 1500 minor units
 *
 * Getting this wrong does not fail loudly. It produces prices wrong by a factor
 * of 100 or 1000, which surfaces as a customer being charged the wrong amount.
 * Encoding the exponent alongside the code makes that class of error
 * structurally impossible.
 *
 * A class rather than an enum, deliberately: enums cannot be extended, and a
 * commercial product must be able to support a currency we did not anticipate
 * without a code change to a sealed type.
 *
 * @see Money
 */
final readonly class Currency
{
    /**
     * ISO 4217 minor-unit exponents for currencies with a non-standard value,
     * plus the majors we expect to see most often.
     *
     * Any valid-looking code not listed here is accepted with exponent 2, the
     * ISO default. Rejecting unknown codes would make the plugin unusable in
     * markets we have not explicitly enumerated, which is a worse failure than
     * assuming the overwhelmingly common exponent.
     *
     * @var array<string, int>
     */
    private const EXPONENTS = [
        // Zero-decimal currencies.
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'JPY' => 0,
        'KMF' => 0, 'KRW' => 0, 'MGA' => 0, 'PYG' => 0, 'RWF' => 0,
        'UGX' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0,
        'XPF' => 0,

        // Three-decimal currencies.
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3,
        'OMR' => 3, 'TND' => 3,

        // Common two-decimal currencies, listed explicitly for clarity.
        'AED' => 2, 'AUD' => 2, 'CAD' => 2, 'CHF' => 2, 'CNY' => 2,
        'EGP' => 2, 'EUR' => 2, 'GBP' => 2, 'INR' => 2, 'MAD' => 2,
        'NZD' => 2, 'QAR' => 2, 'SAR' => 2, 'SEK' => 2, 'TRY' => 2,
        'USD' => 2, 'ZAR' => 2,
    ];

    private const DEFAULT_EXPONENT = 2;

    private function __construct(
        public string $code,
        public int $exponent,
    ) {
    }

    /**
     * Builds a currency from its ISO 4217 alphabetic code.
     *
     * @throws InvalidValueException When the code is not three ASCII letters.
     */
    public static function fromCode(string $code): self
    {
        $normalised = strtoupper(trim($code));

        if (preg_match('/^[A-Z]{3}$/', $normalised) !== 1) {
            throw InvalidValueException::because(
                'Currency code',
                'must be exactly three letters (ISO 4217)',
                $code
            );
        }

        return new self(
            $normalised,
            self::EXPONENTS[$normalised] ?? self::DEFAULT_EXPONENT
        );
    }

    /**
     * The number of minor units in one major unit: 100 for USD, 1 for JPY.
     */
    public function subunits(): int
    {
        return 10 ** $this->exponent;
    }

    public function equals(self $other): bool
    {
        return $this->code === $other->code;
    }

    public function __toString(): string
    {
        return $this->code;
    }
}
