<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Customer;

use AutoWashManager\Application\Customer\Command\CreateCustomer;
use AutoWashManager\Application\Customer\Command\UpdateCustomerDetails;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerType;
use AutoWashManager\Domain\Customer\Name\BusinessName;
use AutoWashManager\Domain\Customer\Name\CustomerName;
use AutoWashManager\Domain\Customer\Name\PersonName;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PhoneNumber;
use LogicException;

/**
 * Turns a sanitised customer submission into commands, or into field errors.
 *
 * THE ONE THING THIS DOES THAT NO OTHER FORM INPUT DOES: it chooses which value
 * object to build. A customer's name is polymorphic — PersonName for an
 * individual, BusinessName for an organisation — and the posted type decides
 * which. The type is never carried onward as a separate field, because the
 * aggregate reads it back off the name; passing both would allow a submission to
 * describe an Individual holding a company name, which is the contradiction the
 * Domain exists to prevent.
 *
 * Only the fields belonging to the chosen type are read. A submission that fills
 * in a company name and then selects "Individual" gets a person, and the company
 * field is ignored rather than smuggled through — which is what makes the
 * no-JavaScript form safe: both field groups are always posted.
 *
 * ONE FORM, THREE COMMANDS ON EDIT. The Application layer deliberately splits
 * details, phone and marketing consent, and those commands are reused rather
 * than merged into a new one. The phone is separate because it is the business
 * identity and can be refused; consent is separate because it is a legal fact
 * with its own audit trail.
 *
 * THE UNIQUENESS RULE IS NOT CHECKED HERE. "No two customers at a branch share a
 * number" spans rows, so it lives in CustomerService behind the repository's
 * phoneExists() seam. This form cannot see the other rows and must not pretend
 * to.
 *
 * DELIBERATELY FREE OF WORDPRESS, like every other FormInput: the controller does
 * the unslashing and sanitising, this does the value-object conversion, and that
 * split is what makes every branch of the form's behaviour unit-testable with
 * WordPress unloaded.
 */
final class CustomerFormInput
{
    /**
     * @param array<string, string> $errors Field name => message.
     */
    private function __construct(
        private readonly array $errors,
        private readonly ?CreateCustomer $createCommand = null,
        private readonly ?UpdateCustomerDetails $updateCommand = null,
        private readonly ?PhoneNumber $phone = null,
        private readonly bool $marketingConsent = false,
    ) {
    }

    /**
     * @param array<string, string> $input Already sanitised.
     */
    public static function forCreate(BranchId $branchId, array $input): self
    {
        $errors = [];

        $name  = self::name($input, $errors);
        $phone = self::parsePhone($input, $errors);
        $email = self::optionalEmail($input, $errors);

        if ($errors !== [] || null === $name || null === $phone) {
            return new self($errors);
        }

        return new self($errors, new CreateCustomer(
            branchId: $branchId,
            name: $name,
            phone: $phone,
            email: $email,
            notes: self::optionalText($input, 'notes'),
            marketingConsent: self::checkbox($input, 'marketing_consent'),
            preferredLanguage: self::optionalText($input, 'preferred_language'),
        ));
    }

    /**
     * @param array<string, string> $input Already sanitised.
     */
    public static function forUpdate(CustomerId $customerId, array $input): self
    {
        $errors = [];

        $name  = self::name($input, $errors);
        $phone = self::parsePhone($input, $errors);
        $email = self::optionalEmail($input, $errors);

        if ($errors !== [] || null === $name || null === $phone) {
            return new self($errors);
        }

        return new self(
            $errors,
            null,
            new UpdateCustomerDetails(
                customerId: $customerId,
                name: $name,
                email: $email,
                notes: self::optionalText($input, 'notes'),
                preferredLanguage: self::optionalText($input, 'preferred_language'),
            ),
            $phone,
            self::checkbox($input, 'marketing_consent')
        );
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

    public function createCommand(): CreateCustomer
    {
        return $this->createCommand ?? throw new LogicException('No create command; check isValid() first.');
    }

    public function updateCommand(): UpdateCustomerDetails
    {
        return $this->updateCommand ?? throw new LogicException('No update command; check isValid() first.');
    }

    /**
     * The number an edit submitted, for ChangeCustomerPhone.
     */
    public function phone(): PhoneNumber
    {
        return $this->phone ?? throw new LogicException('No phone; check isValid() first.');
    }

    /**
     * The consent decision an edit submitted, for SetMarketingConsent.
     */
    public function marketingConsent(): bool
    {
        return $this->marketingConsent;
    }

    // -----------------------------------------------------------------------
    // Field readers
    // -----------------------------------------------------------------------

    /**
     * Builds the name value object the posted type calls for.
     *
     * Errors are recorded against the field the operator can actually see and
     * correct — company_name for a business, first_name for a person — rather
     * than against an abstract "name".
     *
     * @param array<string, string> $input
     * @param array<string, string> $errors
     */
    private static function name(array $input, array &$errors): ?CustomerName
    {
        if (CustomerType::Business === self::type($input)) {
            $company = self::text($input, 'company_name');

            if ('' === $company) {
                $errors['company_name'] = 'Company name is required.';

                return null;
            }

            try {
                return BusinessName::of($company);
            } catch (InvalidValueException $e) {
                $errors['company_name'] = $e->getMessage();

                return null;
            }
        }

        $first = self::text($input, 'first_name');

        if ('' === $first) {
            $errors['first_name'] = 'First name is required.';

            return null;
        }

        try {
            // A last name is genuinely optional: the aggregate accepts a
            // mononym, and refusing one here would be a rule it never stated.
            return PersonName::of($first, self::text($input, 'last_name'));
        } catch (InvalidValueException $e) {
            $errors['first_name'] = $e->getMessage();

            return null;
        }
    }

    /**
     * The phone is required — it is the customer's business identity, not a
     * contact detail, so a customer cannot exist without one.
     *
     * @param array<string, string> $input
     * @param array<string, string> $errors
     */
    private static function parsePhone(array $input, array &$errors): ?PhoneNumber
    {
        $value = self::text($input, 'phone');

        if ('' === $value) {
            $errors['phone'] = 'Phone number is required.';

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
     * @param array<string, string> $input
     * @param array<string, string> $errors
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
     * Anything that is not an explicit "business" is an individual, which is the
     * aggregate's own default and the safer reading of a tampered field.
     *
     * @param array<string, string> $input
     */
    private static function type(array $input): CustomerType
    {
        return CustomerType::Business->value === self::text($input, 'type')
            ? CustomerType::Business
            : CustomerType::Individual;
    }

    /**
     * @param array<string, string> $input
     */
    private static function checkbox(array $input, string $key): bool
    {
        return '1' === self::text($input, $key);
    }

    /**
     * @param array<string, string> $input
     */
    private static function optionalText(array $input, string $key): ?string
    {
        $value = self::text($input, $key);

        return '' === $value ? null : $value;
    }

    /**
     * @param array<string, string> $input
     */
    private static function text(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
