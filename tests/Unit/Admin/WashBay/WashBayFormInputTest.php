<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Admin\WashBay;

use AutoWashManager\Admin\WashBay\WashBayFormInput;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\WashBay\WashBayId;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * The wash bay form's validation behaviour, tested with WordPress unloaded.
 *
 * Same split as the other FormInput suites: the controller does the WordPress
 * half of input handling, this class does the value-object half, and that is
 * what makes every branch of the form's behaviour assertable.
 *
 * The structural assertions carry unusual weight here, because this form's
 * defining property is what it REFUSES to do: it produces a rename on edit
 * rather than a bespoke update command, it never sets a display order, and it
 * never answers the duplicate-label question that belongs to the service.
 *
 * @covers \AutoWashManager\Admin\WashBay\WashBayFormInput
 */
final class WashBayFormInputTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    public function testAValidSubmissionProducesACreateCommand(): void
    {
        $form = WashBayFormInput::forCreate(BranchId::fromInt(1), $this->validInput());

        $this->assertTrue($form->isValid());

        $command = $form->createCommand();

        $this->assertSame(1, $command->branchId->toInt());
        $this->assertSame('Bay 1', $command->name);
    }

    public function testAMissingLabelIsReported(): void
    {
        $form = WashBayFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['name' => '']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('name', $form->errors());
    }

    public function testAWhitespaceOnlyLabelIsTreatedAsMissing(): void
    {
        $form = WashBayFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['name' => '   ']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('name', $form->errors());
    }

    public function testAnInvalidSubmissionRefusesToHandOverACommand(): void
    {
        $this->expectException(LogicException::class);

        WashBayFormInput::forCreate(BranchId::fromInt(1), [])->createCommand();
    }

    public function testTheCreateCommandCarriesNoDisplayOrder(): void
    {
        // Structural: ordering is expressed once, as a whole sequence, on the
        // list screen. The form must not offer a second way to set it.
        $command = WashBayFormInput::forCreate(BranchId::fromInt(1), $this->validInput())->createCommand();

        $this->assertSame(0, $command->displayOrder);
    }

    public function testTheDuplicateLabelRuleIsNotAnsweredHere(): void
    {
        // "No two ACTIVE bays at a branch share a label" spans rows and needs the
        // normalised label, so it lives in WashBayService behind the repository's
        // activeNameExists() seam. This form cannot see the other rows, so a
        // label it has no reason to reject must pass.
        $form = WashBayFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['name' => 'Bay 1']));

        $this->assertTrue($form->isValid());
    }

    public function testLabelNormalisationIsLeftToTheAggregate(): void
    {
        // The form only insists the field is not blank; how a label is trimmed
        // and collapsed is WashBay's business, and duplicating it here would
        // create a second copy that could drift.
        $command = WashBayFormInput::forCreate(
            BranchId::fromInt(1),
            $this->validInput(['name' => '  Bay   2  '])
        )->createCommand();

        $this->assertSame('Bay   2', $command->name);
    }

    // ---------------------------------------------------------------------
    // Update
    // ---------------------------------------------------------------------

    public function testAValidUpdateProducesARenameCommand(): void
    {
        // The Application layer offers no "update details" verb for a bay,
        // because a label is all there is to edit. No command was invented to
        // look symmetrical with Service or Staff.
        $form = WashBayFormInput::forUpdate(WashBayId::fromInt(7), $this->validInput());

        $this->assertTrue($form->isValid());

        $command = $form->renameCommand();

        $this->assertSame(7, $command->washBayId->toInt());
        $this->assertSame('Bay 1', $command->name);
    }

    public function testTheRenameCommandCarriesNoBranch(): void
    {
        // Structural: a bay is physically at one location for the life of the
        // record, so the command has no field for one and an edit cannot move it.
        $this->assertFalse(
            property_exists(
                WashBayFormInput::forUpdate(WashBayId::fromInt(7), $this->validInput())->renameCommand(),
                'branchId'
            )
        );
    }

    public function testAnInvalidUpdateRefusesToHandOverACommand(): void
    {
        $this->expectException(LogicException::class);

        WashBayFormInput::forUpdate(WashBayId::fromInt(7), [])->renameCommand();
    }

    public function testTheFormNeverProducesAStatusChange(): void
    {
        // Taking a bay out of service is a row action, not a form field, because
        // returning it can be refused and that refusal belongs beside the list.
        $this->assertFalse(method_exists(WashBayFormInput::class, 'statusCommand'));
    }

    // ---------------------------------------------------------------------
    // Reorder
    // ---------------------------------------------------------------------

    public function testPositionsBecomeAnOrderedListOfIdentifiers(): void
    {
        $ordered = WashBayFormInput::orderedIdsFrom([5 => '2', 9 => '0', 3 => '1']);

        $this->assertSame([9, 3, 5], array_map(static fn ($id): int => $id->toInt(), $ordered));
    }

    public function testEqualPositionsKeepTheOrderTheyArrivedIn(): void
    {
        // A submission that numbers every bay the same should change nothing,
        // not shuffle the running order.
        $ordered = WashBayFormInput::orderedIdsFrom([4 => '1', 5 => '1', 6 => '1']);

        $this->assertSame([4, 5, 6], array_map(static fn ($id): int => $id->toInt(), $ordered));
    }

    public function testUnusableIdentifiersAreDropped(): void
    {
        // A tampered or malformed key must not become a lookup.
        $ordered = WashBayFormInput::orderedIdsFrom([0 => '1', -3 => '2', 7 => '3']);

        $this->assertSame([7], array_map(static fn ($id): int => $id->toInt(), $ordered));
    }

    public function testAnEmptySubmissionYieldsAnEmptyOrder(): void
    {
        $this->assertSame([], WashBayFormInput::orderedIdsFrom([]));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function validInput(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Bay 1',
        ], $overrides);
    }
}
