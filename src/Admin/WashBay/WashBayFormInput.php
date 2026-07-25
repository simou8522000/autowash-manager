<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\WashBay;

use AutoWashManager\Application\WashBay\Command\CreateWashBay;
use AutoWashManager\Application\WashBay\Command\RenameWashBay;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\WashBay\WashBayId;
use LogicException;

/**
 * Turns a sanitised bay submission into a command, or into field errors.
 *
 * The narrowest form input in the project: a bay has one editable field, its
 * label. Everything else about a bay — whether it is in service, and where it
 * sits in the running order — is a separate operation with its own command.
 *
 * ONE FORM, ONE COMMAND, AND ON EDIT IT IS A RENAME. The Application layer offers
 * no "update details" verb for a bay because there are no details to update
 * beyond the label, so forUpdate() produces RenameWashBay rather than a new
 * command invented to look symmetrical with Service or Staff.
 *
 * THE DUPLICATE-LABEL RULE IS NOT CHECKED HERE. "No two ACTIVE bays at a branch
 * share a label" spans rows and needs the normalised label, so it lives in
 * WashBayService behind the repository's activeNameExists() seam. Re-implementing
 * it here would give the module two answers that could disagree — and this one
 * would be the wrong one, because it cannot see the other rows.
 *
 * DELIBERATELY FREE OF WORDPRESS, like every other FormInput: the controller does
 * the unslashing and sanitising, this does the value-object conversion, and that
 * split is what makes the form's behaviour unit-testable with WordPress unloaded.
 */
final class WashBayFormInput
{
    /**
     * @param array<string, string> $errors Field name => message.
     */
    private function __construct(
        private readonly array $errors,
        private readonly ?CreateWashBay $createCommand = null,
        private readonly ?RenameWashBay $renameCommand = null,
    ) {
    }

    /**
     * @param array<string, string> $input Already sanitised.
     */
    public static function forCreate(BranchId $branchId, array $input): self
    {
        $errors = [];

        $name = self::requiredText($input, 'name', 'Label', $errors);

        if ($errors !== []) {
            return new self($errors);
        }

        return new self($errors, new CreateWashBay(
            branchId: $branchId,
            name: $name,
        ));
    }

    /**
     * @param array<string, string> $input Already sanitised.
     */
    public static function forUpdate(WashBayId $washBayId, array $input): self
    {
        $errors = [];

        $name = self::requiredText($input, 'name', 'Label', $errors);

        if ($errors !== []) {
            return new self($errors);
        }

        return new self($errors, null, new RenameWashBay(
            washBayId: $washBayId,
            name: $name,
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

    public function createCommand(): CreateWashBay
    {
        return $this->createCommand ?? throw new LogicException('No create command; check isValid() first.');
    }

    public function renameCommand(): RenameWashBay
    {
        return $this->renameCommand ?? throw new LogicException('No rename command; check isValid() first.');
    }

    /**
     * Turns a map of bay id => position into the ordered list a reorder command
     * expects.
     *
     * ReorderWashBays is positional: the id at index 0 becomes display order 0.
     * The form collects a number per row because that works without JavaScript,
     * so translating it into a sequence happens here — a format conversion, not a
     * decision. Ties keep the order the rows arrived in, so a submission that
     * numbers everything 1 changes nothing rather than shuffling the bays.
     *
     * @param array<int|string, string> $positions
     *
     * @return list<WashBayId>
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
            static fn (array $row): WashBayId => WashBayId::fromInt($row['id']),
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
     */
    private static function text(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
