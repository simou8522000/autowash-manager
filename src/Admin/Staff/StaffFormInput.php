<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Staff;

use AutoWashManager\Application\Staff\Command\CreateStaff;
use AutoWashManager\Application\Staff\Command\UpdateStaffDetails;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Staff\StaffId;
use LogicException;

/**
 * Turns a sanitised roster submission into a command, or into field errors.
 *
 * The simplest form input in the project, because Staff is the smallest
 * aggregate: a name and an optional phone number. Shifts, skills, pay and
 * WordPress accounts belong to later modules, and this form holds no field,
 * placeholder or hidden input for any of them.
 *
 * ONE FORM, ONE COMMAND. Unlike ServiceFormInput — where the Application layer
 * splits details, price and visibility — UpdateStaffDetails already carries both
 * editable fields, so an edit produces exactly one command. No new command was
 * invented and none was widened.
 *
 * NO NAME UNIQUENESS CHECK, here or anywhere. Two staff called John Smith is
 * ordinary; the aggregate says so, the repository has no query for it, and this
 * form must not quietly introduce a rule the domain rejected.
 *
 * DELIBERATELY FREE OF WORDPRESS, like BranchFormInput and ServiceFormInput: the
 * controller does the unslashing and sanitising, this does the value-object
 * conversion, and that split is what makes every branch of the form's behaviour
 * unit-testable with WordPress unloaded.
 *
 * IT COLLECTS ERRORS RATHER THAN THROWING ON THE FIRST, so an operator correcting
 * two mistakes needs one round trip rather than two.
 */
final class StaffFormInput
{
    /**
     * @param array<string, string> $errors Field name => message.
     */
    private function __construct(
        private readonly array $errors,
        private readonly ?CreateStaff $createCommand = null,
        private readonly ?UpdateStaffDetails $updateCommand = null,
    ) {
    }

    /**
     * @param array<string, string> $input Already sanitised.
     */
    public static function forCreate(BranchId $branchId, array $input): self
    {
        $errors = [];

        $fullName = self::requiredText($input, 'full_name', 'Name', $errors);
        $phone    = self::optionalPhone($input, $errors);

        if ($errors !== []) {
            return new self($errors);
        }

        return new self($errors, new CreateStaff(
            branchId: $branchId,
            fullName: $fullName,
            phone: $phone,
        ));
    }

    /**
     * @param array<string, string> $input Already sanitised.
     */
    public static function forUpdate(StaffId $staffId, array $input): self
    {
        $errors = [];

        $fullName = self::requiredText($input, 'full_name', 'Name', $errors);
        $phone    = self::optionalPhone($input, $errors);

        if ($errors !== []) {
            return new self($errors);
        }

        return new self($errors, null, new UpdateStaffDetails(
            staffId: $staffId,
            fullName: $fullName,
            phone: $phone,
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

    public function createCommand(): CreateStaff
    {
        return $this->createCommand ?? throw new LogicException('No create command; check isValid() first.');
    }

    public function updateCommand(): UpdateStaffDetails
    {
        return $this->updateCommand ?? throw new LogicException('No update command; check isValid() first.');
    }

    /**
     * Turns a map of staff id => position into the ordered list a reorder
     * command expects.
     *
     * ReorderStaff is positional: the id at index 0 becomes display order 0. The
     * form collects a number per row because that works without JavaScript, so
     * translating it into a sequence happens here — a format conversion, not a
     * decision. Ties keep the order the rows arrived in, so a submission that
     * numbers everything 1 changes nothing rather than shuffling the roster.
     *
     * @param array<int|string, string> $positions
     *
     * @return list<StaffId>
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
            static fn (array $row): StaffId => StaffId::fromInt($row['id']),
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
     * A cleared field means "no number held", which is a real change the
     * aggregate records — not an absent one it should ignore.
     *
     * @param array<string, string> $input
     * @param array<string, string> $errors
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
     * @param array<string, string> $input
     */
    private static function text(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
