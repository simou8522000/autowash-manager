<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\ServiceCatalog;

use AutoWashManager\Application\ServiceCatalog\Command\CreateService;
use AutoWashManager\Application\ServiceCatalog\Command\UpdateServiceDetails;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use LogicException;

/**
 * Turns a sanitised catalogue submission into commands, or into field errors.
 *
 * The Branch counterpart with two differences the domain forces:
 *
 * 1. PRICE IS A DECIMAL STRING, NEVER A FLOAT. Money::fromDecimalString parses
 *    digit by digit precisely because "by the time 25.50 has been through a
 *    float parameter, the value may already be 25.499999999999996". Reading the
 *    field as a float here would reintroduce the imprecision Money exists to
 *    prevent, one layer before it is stored.
 *
 * 2. ONE FORM, THREE COMMANDS. The Application layer splits editing a service
 *    into updateDetails / changePrice / changeVisibility, and those commands are
 *    reused rather than merged. So an edit produces up to three commands from
 *    one submission — the controller applies each in turn, and each is a no-op
 *    when nothing changed.
 *
 * DELIBERATELY FREE OF WORDPRESS, like BranchFormInput: the controller does the
 * unslashing and sanitising, this does the value-object conversion, and that
 * split is what makes every branch of the form's behaviour unit-testable with
 * WordPress unloaded.
 */
final class ServiceFormInput
{
    /**
     * @param array<string, string> $errors Field name => message.
     */
    private function __construct(
        private readonly array $errors,
        private readonly ?CreateService $createCommand = null,
        private readonly ?UpdateServiceDetails $updateCommand = null,
        private readonly ?Money $price = null,
        private readonly bool $isPublic = true,
    ) {
    }

    /**
     * @param array<string, string> $input Already sanitised.
     */
    public static function forCreate(BranchId $branchId, Currency $currency, array $input): self
    {
        $errors = [];

        $name     = self::requiredText($input, 'name', 'Name', $errors);
        $duration = self::duration($input, $errors);
        $price    = self::parsePrice($input, $currency, $errors);

        if ($errors !== [] || null === $price) {
            return new self($errors);
        }

        return new self($errors, new CreateService(
            branchId: $branchId,
            name: $name,
            price: $price,
            durationMinutes: $duration,
            description: self::optionalText($input, 'description'),
            isPublic: self::checkbox($input, 'is_public'),
        ));
    }

    /**
     * @param array<string, string> $input Already sanitised.
     */
    public static function forUpdate(ServiceId $serviceId, Currency $currency, array $input): self
    {
        $errors = [];

        $name     = self::requiredText($input, 'name', 'Name', $errors);
        $duration = self::duration($input, $errors);
        $price    = self::parsePrice($input, $currency, $errors);

        if ($errors !== [] || null === $price) {
            return new self($errors);
        }

        return new self(
            $errors,
            null,
            new UpdateServiceDetails(
                serviceId: $serviceId,
                name: $name,
                durationMinutes: $duration,
                description: self::optionalText($input, 'description'),
            ),
            $price,
            self::checkbox($input, 'is_public')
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

    public function createCommand(): CreateService
    {
        return $this->createCommand ?? throw new LogicException('No create command; check isValid() first.');
    }

    public function updateCommand(): UpdateServiceDetails
    {
        return $this->updateCommand ?? throw new LogicException('No update command; check isValid() first.');
    }

    /**
     * The price an edit submitted, for ChangeServicePrice.
     */
    public function price(): Money
    {
        return $this->price ?? throw new LogicException('No price; check isValid() first.');
    }

    /**
     * The visibility an edit submitted, for ChangeServiceVisibility.
     */
    public function isPublic(): bool
    {
        return $this->isPublic;
    }

    /**
     * Turns a map of service id => position into the ordered list a reorder
     * command expects.
     *
     * ReorderServices is positional: the id at index 0 becomes display order 0.
     * The form collects a number per row because that works without JavaScript,
     * so translating it into a sequence happens here — a format conversion, not
     * a decision. Ties keep the order the rows arrived in, so a submission that
     * numbers everything 1 changes nothing rather than shuffling.
     *
     * @param array<int|string, string> $positions
     *
     * @return list<ServiceId>
     */
    public static function orderedIdsFrom(array $positions): array
    {
        $rows = [];

        foreach ($positions as $id => $position) {
            $id = (int) $id;

            if ($id < 1) {
                continue;
            }

            $rows[] = ['id' => $id, 'position' => (int) $position];
        }

        usort($rows, static fn (array $a, array $b): int => $a['position'] <=> $b['position']);

        return array_map(
            static fn (array $row): ServiceId => ServiceId::fromInt($row['id']),
            $rows
        );
    }

    // -----------------------------------------------------------------------
    // Field readers
    // -----------------------------------------------------------------------

    /**
     * @param array<string, string> $input
     * @param array<string, string> $errors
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
     * @param array<string, string> $input
     * @param array<string, string> $errors
     */
    private static function parsePrice(array $input, Currency $currency, array &$errors): ?Money
    {
        $value = self::text($input, 'price');

        if ('' === $value) {
            $errors['price'] = 'Price is required.';

            return null;
        }

        try {
            return Money::fromDecimalString($value, $currency);
        } catch (InvalidValueException $e) {
            // Includes "SAR allows at most 2 decimal place(s), 3 given" — a
            // message worth showing verbatim, because the operator can act on it.
            $errors['price'] = $e->getMessage();

            return null;
        }
    }

    /**
     * @param array<string, string> $input
     * @param array<string, string> $errors
     */
    private static function duration(array $input, array &$errors): int
    {
        $value = self::text($input, 'duration_minutes');

        if ('' === $value) {
            $errors['duration_minutes'] = 'Duration is required.';

            return 0;
        }

        if (1 !== preg_match('/^\d+$/', $value)) {
            $errors['duration_minutes'] = 'Duration must be a whole number of minutes.';

            return 0;
        }

        // How SHORT a service may be is the aggregate's rule, not this one's.
        return (int) $value;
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
