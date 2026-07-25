<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Branch;

use AutoWashManager\Application\Branch\Command\CreateBranch;
use AutoWashManager\Application\Branch\Command\UpdateBranchDetails;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Shared\Timezone;

/**
 * Turns a sanitised form submission into a command, or into field errors.
 *
 * THIS IS THE BOUNDARY the value objects assume. Commands carry Timezone,
 * Currency, PhoneNumber and EmailAddress rather than strings, and something has
 * to perform that conversion: by the time a command exists the timezone is a
 * real timezone. That conversion is the only place a value object's rejection
 * can be turned into a message beside the field that caused it.
 *
 * DELIBERATELY FREE OF WORDPRESS. Not one WordPress function is called here,
 * which is what makes the whole of the form's validation behaviour unit-testable
 * with WordPress unloaded. The controller does the WordPress-specific work —
 * unslashing and sanitising raw superglobals — and hands this class an array of
 * clean strings. Splitting it that way means the interesting half is testable
 * and the untestable half is three lines long.
 *
 * IT COLLECTS ERRORS RATHER THAN THROWING ON THE FIRST. A form that reports one
 * problem per submission makes an operator correct four mistakes in four
 * round trips. Every field is attempted, and every failure is recorded against
 * the field that produced it.
 */
final class BranchFormInput
{
    /**
     * @param array<string, string> $errors Field name => message.
     */
    private function __construct(
        private readonly array $errors,
        private readonly ?CreateBranch $createCommand = null,
        private readonly ?UpdateBranchDetails $updateCommand = null,
    ) {
    }

    /**
     * @param array<string, string|list<string>> $input Already sanitised.
     */
    public static function forCreate(array $input): self
    {
        $errors = [];

        $name     = self::requiredText($input, 'name', 'Name', $errors);
        $timezone = self::timezone($input, $errors);
        $currency = self::currency($input, $errors);

        if ($errors !== [] || null === $timezone || null === $currency) {
            return new self($errors);
        }

        return new self($errors, new CreateBranch(
            name: $name,
            timezone: $timezone,
            currency: $currency,
        ));
    }

    /**
     * @param array<string, string|list<string>> $input Already sanitised.
     */
    public static function forUpdate(BranchId $branchId, array $input): self
    {
        $errors = [];

        $name     = self::requiredText($input, 'name', 'Name', $errors);
        $timezone = self::timezone($input, $errors);
        $currency = self::currency($input, $errors);
        $phone    = self::optionalPhone($input, $errors);
        $email    = self::optionalEmail($input, $errors);

        if ($errors !== [] || null === $timezone || null === $currency) {
            return new self($errors);
        }

        return new self($errors, null, new UpdateBranchDetails(
            branchId: $branchId,
            name: $name,
            timezone: $timezone,
            currency: $currency,
            phone: $phone,
            email: $email,
            addressLines: self::addressLines($input),
            city: self::optionalText($input, 'city'),
            countryCode: self::optionalText($input, 'country_code'),
        ));
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    /**
     * @return array<string, string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @throws \LogicException When the input was not valid.
     */
    public function createCommand(): CreateBranch
    {
        return $this->createCommand ?? throw new \LogicException('No create command; check isValid() first.');
    }

    /**
     * @throws \LogicException When the input was not valid.
     */
    public function updateCommand(): UpdateBranchDetails
    {
        return $this->updateCommand ?? throw new \LogicException('No update command; check isValid() first.');
    }

    // -----------------------------------------------------------------------
    // Field readers
    //
    // Each converts one field and records a message against that field's name
    // rather than aborting, so the form can report everything at once.
    // -----------------------------------------------------------------------

    /**
     * @param array<string, string|list<string>> $input
     * @param array<string, string>              $errors
     */
    private static function requiredText(array $input, string $key, string $label, array &$errors): string
    {
        $value = self::text($input, $key);

        if ('' === $value) {
            $errors[$key] = sprintf('%s is required.', $label);
        }

        return $value;
    }

    /**
     * @param array<string, string|list<string>> $input
     * @param array<string, string>              $errors
     */
    private static function timezone(array $input, array &$errors): ?Timezone
    {
        $value = self::text($input, 'timezone');

        if ('' === $value) {
            $errors['timezone'] = 'Timezone is required.';

            return null;
        }

        try {
            return Timezone::fromString($value);
        } catch (InvalidValueException $e) {
            $errors['timezone'] = $e->getMessage();

            return null;
        }
    }

    /**
     * @param array<string, string|list<string>> $input
     * @param array<string, string>              $errors
     */
    private static function currency(array $input, array &$errors): ?Currency
    {
        $value = self::text($input, 'currency');

        if ('' === $value) {
            $errors['currency'] = 'Currency is required.';

            return null;
        }

        try {
            return Currency::fromCode($value);
        } catch (InvalidValueException $e) {
            $errors['currency'] = $e->getMessage();

            return null;
        }
    }

    /**
     * @param array<string, string|list<string>> $input
     * @param array<string, string>              $errors
     */
    private static function optionalPhone(array $input, array &$errors): ?PhoneNumber
    {
        $value = self::text($input, 'phone');

        if ('' === $value) {
            return null;
        }

        try {
            return PhoneNumber::fromInput($value);
        } catch (InvalidValueException $e) {
            $errors['phone'] = $e->getMessage();

            return null;
        }
    }

    /**
     * @param array<string, string|list<string>> $input
     * @param array<string, string>              $errors
     */
    private static function optionalEmail(array $input, array &$errors): ?EmailAddress
    {
        $value = self::text($input, 'email');

        if ('' === $value) {
            return null;
        }

        try {
            return EmailAddress::fromString($value);
        } catch (InvalidValueException $e) {
            $errors['email'] = $e->getMessage();

            return null;
        }
    }

    /**
     * @param array<string, string|list<string>> $input
     *
     * @return list<string>
     */
    private static function addressLines(array $input): array
    {
        $lines = [];

        foreach (['address_line_1', 'address_line_2'] as $key) {
            $value = self::text($input, $key);

            if ('' !== $value) {
                $lines[] = $value;
            }
        }

        return $lines;
    }

    /**
     * @param array<string, string|list<string>> $input
     */
    private static function optionalText(array $input, string $key): ?string
    {
        $value = self::text($input, $key);

        return '' === $value ? null : $value;
    }

    /**
     * @param array<string, string|list<string>> $input
     */
    private static function text(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
