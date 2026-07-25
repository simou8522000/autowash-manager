<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Admin\Branch;

use AutoWashManager\Admin\Branch\BranchFormInput;
use AutoWashManager\Domain\Branch\BranchId;
use PHPUnit\Framework\TestCase;

/**
 * The form's validation behaviour, tested with WordPress unloaded.
 *
 * WHY THIS CLASS IS TESTABLE AT ALL. The controller performs the WordPress half
 * of input handling — unslashing and sanitising superglobals — and hands this
 * class clean strings. That split is what lets every branching decision the form
 * makes be exercised here, leaving the untestable part three lines long. A
 * controller that validated inline would have put all of this behind
 * admin-post.php, where none of it could be asserted.
 *
 * @covers \AutoWashManager\Admin\Branch\BranchFormInput
 */
final class BranchFormInputTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    public function testAValidSubmissionProducesACreateCommand(): void
    {
        $form = BranchFormInput::forCreate($this->validCreateInput());

        $this->assertTrue($form->isValid());

        $command = $form->createCommand();

        $this->assertSame('Riyadh Main', $command->name);
        $this->assertSame('Asia/Riyadh', $command->timezone->identifier);
        $this->assertSame('SAR', $command->currency->code);
        $this->assertNull($command->slug, 'The service derives the slug from the name.');
    }

    public function testAMissingNameIsReported(): void
    {
        $form = BranchFormInput::forCreate($this->validCreateInput(['name' => '']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('name', $form->errors());
    }

    public function testWhitespaceIsNotAName(): void
    {
        $form = BranchFormInput::forCreate($this->validCreateInput(['name' => '   ']));

        $this->assertFalse($form->isValid());
    }

    public function testAnUnusableTimezoneIsReportedAgainstItsField(): void
    {
        // The value object refuses it; this turns the refusal into a message
        // beside the field that caused it.
        $form = BranchFormInput::forCreate($this->validCreateInput(['timezone' => 'Mars/Olympus']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('timezone', $form->errors());
    }

    public function testAnUnusableCurrencyIsReportedAgainstItsField(): void
    {
        $form = BranchFormInput::forCreate($this->validCreateInput(['currency' => 'XX']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('currency', $form->errors());
    }

    public function testEveryProblemIsReportedAtOnce(): void
    {
        // A form that reports one problem per submission makes an operator
        // correct three mistakes in three round trips.
        $form = BranchFormInput::forCreate([
            'name'     => '',
            'timezone' => 'Nowhere/Nothing',
            'currency' => '!!',
        ]);

        $this->assertCount(3, $form->errors());
    }

    public function testAnInvalidSubmissionRefusesToHandOverACommand(): void
    {
        $this->expectException(\LogicException::class);

        BranchFormInput::forCreate(['name' => ''])->createCommand();
    }

    public function testSurroundingWhitespaceIsTrimmed(): void
    {
        $form = BranchFormInput::forCreate($this->validCreateInput(['name' => '  Riyadh Main  ']));

        $this->assertSame('Riyadh Main', $form->createCommand()->name);
    }

    public function testMissingKeysBehaveLikeEmptyOnes(): void
    {
        // A hand-crafted POST need not include every field, and a missing key
        // must not be a PHP notice.
        $form = BranchFormInput::forCreate([]);

        $this->assertFalse($form->isValid());
        $this->assertCount(3, $form->errors());
    }

    // ---------------------------------------------------------------------
    // Update
    // ---------------------------------------------------------------------

    public function testAValidUpdateProducesAnUpdateCommandCarryingTheIdentifier(): void
    {
        $form = BranchFormInput::forUpdate(BranchId::fromInt(7), $this->validUpdateInput());

        $this->assertTrue($form->isValid());

        $command = $form->updateCommand();

        $this->assertSame(7, $command->branchId->toInt());
        $this->assertSame('+966500000123', $command->phone?->e164);
        $this->assertSame('branch@example.com', $command->email?->value);
    }

    public function testContactDetailsAreOptional(): void
    {
        // A branch may genuinely have no phone or email on file, and clearing
        // one is a real change rather than a validation failure.
        $form = BranchFormInput::forUpdate(
            BranchId::fromInt(7),
            $this->validUpdateInput(['phone' => '', 'email' => ''])
        );

        $this->assertTrue($form->isValid());
        $this->assertNull($form->updateCommand()->phone);
        $this->assertNull($form->updateCommand()->email);
    }

    public function testAnUnusablePhoneIsReportedRatherThanDiscarded(): void
    {
        $form = BranchFormInput::forUpdate(
            BranchId::fromInt(7),
            $this->validUpdateInput(['phone' => 'not a phone'])
        );

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('phone', $form->errors());
    }

    public function testAnUnusableEmailIsReported(): void
    {
        $form = BranchFormInput::forUpdate(
            BranchId::fromInt(7),
            $this->validUpdateInput(['email' => 'not-an-email'])
        );

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('email', $form->errors());
    }

    public function testEmptyAddressLinesAreDropped(): void
    {
        // Leaving line 2 blank must not store an empty string the aggregate
        // would then have to filter.
        $form = BranchFormInput::forUpdate(
            BranchId::fromInt(7),
            $this->validUpdateInput(['address_line_1' => 'King Fahd Road', 'address_line_2' => '  '])
        );

        $this->assertSame(['King Fahd Road'], $form->updateCommand()->addressLines);
    }

    public function testBlankOptionalTextBecomesNullNotAnEmptyString(): void
    {
        $form = BranchFormInput::forUpdate(
            BranchId::fromInt(7),
            $this->validUpdateInput(['city' => '', 'country_code' => ''])
        );

        $this->assertNull($form->updateCommand()->city);
        $this->assertNull($form->updateCommand()->countryCode);
    }

    public function testTheUpdateCommandCarriesNoSlug(): void
    {
        // Structural: a slug is permanent, so the command has no field for one
        // and the form cannot smuggle a change through.
        $this->assertFalse(
            property_exists($this->validForm()->updateCommand(), 'slug'),
            'A slug is permanent once anything references the branch.'
        );
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function validForm(): BranchFormInput
    {
        return BranchFormInput::forUpdate(BranchId::fromInt(7), $this->validUpdateInput());
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function validCreateInput(array $overrides = []): array
    {
        return array_merge([
            'name'     => 'Riyadh Main',
            'timezone' => 'Asia/Riyadh',
            'currency' => 'SAR',
        ], $overrides);
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function validUpdateInput(array $overrides = []): array
    {
        return array_merge($this->validCreateInput(), [
            'phone'          => '+966500000123',
            'email'          => 'branch@example.com',
            'address_line_1' => '',
            'address_line_2' => '',
            'city'           => 'Riyadh',
            'country_code'   => 'SA',
        ], $overrides);
    }
}
