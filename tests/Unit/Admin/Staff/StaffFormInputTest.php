<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Admin\Staff;

use AutoWashManager\Admin\Staff\StaffFormInput;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Staff\StaffId;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * The roster form's validation behaviour, tested with WordPress unloaded.
 *
 * Same split as BranchFormInputTest and ServiceFormInputTest: the controller does
 * the WordPress half of input handling, this class does the value-object half,
 * and that is what makes every branch of the form's behaviour assertable.
 *
 * The phone assertions carry most of the weight, because it is the only field
 * that converts into a value object and therefore the only one that can fail for
 * a reason worth showing an operator.
 *
 * @covers \AutoWashManager\Admin\Staff\StaffFormInput
 */
final class StaffFormInputTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    public function testAValidSubmissionProducesACreateCommand(): void
    {
        $form = StaffFormInput::forCreate(BranchId::fromInt(1), $this->validInput());

        $this->assertTrue($form->isValid());

        $command = $form->createCommand();

        $this->assertSame(1, $command->branchId->toInt());
        $this->assertSame('Sara Ahmed', $command->fullName);
        $this->assertNotNull($command->phone);
    }

    public function testAMissingNameIsReported(): void
    {
        $form = StaffFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['full_name' => '']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('full_name', $form->errors());
    }

    public function testAWhitespaceOnlyNameIsTreatedAsMissing(): void
    {
        $form = StaffFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['full_name' => '   ']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('full_name', $form->errors());
    }

    public function testEveryProblemIsReportedAtOnce(): void
    {
        $form = StaffFormInput::forCreate(BranchId::fromInt(1), [
            'full_name' => '',
            'phone'     => 'not a phone number',
        ]);

        $this->assertCount(2, $form->errors());
    }

    public function testAnInvalidSubmissionRefusesToHandOverACommand(): void
    {
        $this->expectException(LogicException::class);

        StaffFormInput::forCreate(BranchId::fromInt(1), [])->createCommand();
    }

    public function testTheCreateCommandCarriesNoDisplayOrder(): void
    {
        // Structural: ordering is expressed once, as a whole sequence, on the
        // list screen. The form must not offer a second way to set it.
        $command = StaffFormInput::forCreate(BranchId::fromInt(1), $this->validInput())->createCommand();

        $this->assertSame(0, $command->displayOrder);
    }

    // ---------------------------------------------------------------------
    // Phone
    // ---------------------------------------------------------------------

    public function testAnAbsentPhoneBecomesNullNotAnEmptyValue(): void
    {
        $form = StaffFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['phone' => '']));

        $this->assertTrue($form->isValid());
        $this->assertNull($form->createCommand()->phone);
    }

    public function testAWhitespaceOnlyPhoneIsTreatedAsAbsent(): void
    {
        $form = StaffFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['phone' => '  ']));

        $this->assertTrue($form->isValid());
        $this->assertNull($form->createCommand()->phone);
    }

    public function testAnUnparseablePhoneIsReportedAgainstItsField(): void
    {
        $form = StaffFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['phone' => 'ring me']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('phone', $form->errors());
    }

    public function testAPhoneIsConvertedIntoTheValueObjectTheCommandExpects(): void
    {
        $command = StaffFormInput::forCreate(
            BranchId::fromInt(1),
            $this->validInput(['phone' => '+966 50 000 0123'])
        )->createCommand();

        $this->assertNotNull($command->phone);
        $this->assertSame('966500000123', $command->phone->digits());
    }

    // ---------------------------------------------------------------------
    // Update
    // ---------------------------------------------------------------------

    public function testAValidUpdateProducesOneCommand(): void
    {
        // Unlike the catalogue, an edit is a single command: UpdateStaffDetails
        // already carries both editable fields.
        $form = StaffFormInput::forUpdate(StaffId::fromInt(7), $this->validInput());

        $this->assertTrue($form->isValid());

        $command = $form->updateCommand();

        $this->assertSame(7, $command->staffId->toInt());
        $this->assertSame('Sara Ahmed', $command->fullName);
    }

    public function testClearingThePhoneOnAnEditIsARealChange(): void
    {
        // Null means "no number held" rather than "leave it alone"; the
        // aggregate records the removal.
        $command = StaffFormInput::forUpdate(StaffId::fromInt(7), $this->validInput(['phone' => '']))
            ->updateCommand();

        $this->assertNull($command->phone);
    }

    public function testTheUpdateCommandCarriesNoBranch(): void
    {
        // Structural: someone works at one branch for the life of the record, so
        // the command has no field for one and an edit cannot move them.
        $this->assertFalse(
            property_exists(
                StaffFormInput::forUpdate(StaffId::fromInt(7), $this->validInput())->updateCommand(),
                'branchId'
            )
        );
    }

    public function testAnInvalidUpdateRefusesToHandOverACommand(): void
    {
        $this->expectException(LogicException::class);

        StaffFormInput::forUpdate(StaffId::fromInt(7), [])->updateCommand();
    }

    // ---------------------------------------------------------------------
    // Reorder
    // ---------------------------------------------------------------------

    public function testPositionsBecomeAnOrderedListOfIdentifiers(): void
    {
        $ordered = StaffFormInput::orderedIdsFrom([5 => '2', 9 => '0', 3 => '1']);

        $this->assertSame([9, 3, 5], array_map(static fn ($id): int => $id->toInt(), $ordered));
    }

    public function testEqualPositionsKeepTheOrderTheyArrivedIn(): void
    {
        // A submission that numbers everyone the same should change nothing, not
        // shuffle the roster.
        $ordered = StaffFormInput::orderedIdsFrom([4 => '1', 5 => '1', 6 => '1']);

        $this->assertSame([4, 5, 6], array_map(static fn ($id): int => $id->toInt(), $ordered));
    }

    public function testUnusableIdentifiersAreDropped(): void
    {
        // A tampered or malformed key must not become a lookup.
        $ordered = StaffFormInput::orderedIdsFrom([0 => '1', -3 => '2', 7 => '3']);

        $this->assertSame([7], array_map(static fn ($id): int => $id->toInt(), $ordered));
    }

    public function testAnEmptySubmissionYieldsAnEmptyOrder(): void
    {
        $this->assertSame([], StaffFormInput::orderedIdsFrom([]));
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
            'full_name' => 'Sara Ahmed',
            'phone'     => '+966500000123',
        ], $overrides);
    }
}
