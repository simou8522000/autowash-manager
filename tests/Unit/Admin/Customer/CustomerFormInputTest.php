<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Admin\Customer;

use AutoWashManager\Admin\Customer\CustomerFormInput;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\CustomerType;
use AutoWashManager\Domain\Customer\Name\BusinessName;
use AutoWashManager\Domain\Customer\Name\PersonName;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * The customer form's validation behaviour, tested with WordPress unloaded.
 *
 * Same split as every other FormInput suite: the controller does the WordPress
 * half of input handling, this class does the value-object half.
 *
 * The type-and-name assertions carry most of the weight. This is the only form
 * in the project that chooses WHICH value object to build, and getting it wrong
 * means either a company stored as a person or a submission that quietly carries
 * fields belonging to the type the operator did not pick.
 *
 * @covers \AutoWashManager\Admin\Customer\CustomerFormInput
 */
final class CustomerFormInputTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    public function testAValidIndividualSubmissionProducesACreateCommand(): void
    {
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->validInput());

        $this->assertTrue($form->isValid());

        $command = $form->createCommand();

        $this->assertSame(1, $command->branchId->toInt());
        $this->assertSame('Mohammed Ali', $command->name->displayName());
        $this->assertSame(CustomerType::Individual, $command->name->type());
        $this->assertSame('+966500000123', $command->phone->e164);
    }

    public function testABusinessSubmissionProducesABusinessName(): void
    {
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->businessInput());

        $this->assertTrue($form->isValid());

        $name = $form->createCommand()->name;

        $this->assertInstanceOf(BusinessName::class, $name);
        $this->assertSame('Al-Salam Logistics', $name->displayName());
        $this->assertSame(CustomerType::Business, $name->type());
    }

    public function testAnInvalidSubmissionRefusesToHandOverACommand(): void
    {
        $this->expectException(LogicException::class);

        CustomerFormInput::forCreate(BranchId::fromInt(1), [])->createCommand();
    }

    public function testEveryProblemIsReportedAtOnce(): void
    {
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), [
            'type'       => 'individual',
            'first_name' => '',
            'phone'      => '',
            'email'      => 'not an email',
        ]);

        $this->assertCount(3, $form->errors());
    }

    // ---------------------------------------------------------------------
    // Type and name
    // ---------------------------------------------------------------------

    public function testOnlyTheChosenTypesFieldsAreRead(): void
    {
        // Both groups are always posted, because the form has no JavaScript.
        // A company name must not be smuggled into an individual customer.
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->validInput([
            'company_name' => 'Al-Salam Logistics',
        ]));

        $this->assertInstanceOf(PersonName::class, $form->createCommand()->name);
        $this->assertSame('Mohammed Ali', $form->createCommand()->name->displayName());
    }

    public function testABusinessIgnoresThePersonFields(): void
    {
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->businessInput([
            'first_name' => 'Mohammed',
            'last_name'  => 'Ali',
        ]));

        $this->assertInstanceOf(BusinessName::class, $form->createCommand()->name);
    }

    public function testAnUnknownTypeFallsBackToIndividual(): void
    {
        // The aggregate's own default, and the safer reading of a tampered field.
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['type' => 'nonsense']));

        $this->assertSame(CustomerType::Individual, $form->createCommand()->name->type());
    }

    public function testAMissingFirstNameIsReportedAgainstItsOwnField(): void
    {
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['first_name' => '']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('first_name', $form->errors());
    }

    public function testAMissingCompanyNameIsReportedAgainstItsOwnField(): void
    {
        // The operator sees the field they must fix, not an abstract "name".
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->businessInput(['company_name' => '']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('company_name', $form->errors());
    }

    public function testALastNameIsOptional(): void
    {
        // The aggregate accepts a mononym; refusing one here would be a rule it
        // never stated.
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['last_name' => '']));

        $this->assertTrue($form->isValid());
        $this->assertSame('Mohammed', $form->createCommand()->name->displayName());
    }

    public function testAnOverlongNameIsReported(): void
    {
        // The length rule belongs to the value object; this only surfaces it
        // against the right field.
        $form = CustomerFormInput::forCreate(
            BranchId::fromInt(1),
            $this->validInput(['last_name' => str_repeat('a', 101)])
        );

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('first_name', $form->errors());
    }

    // ---------------------------------------------------------------------
    // Phone
    // ---------------------------------------------------------------------

    public function testAMissingPhoneIsReported(): void
    {
        // The phone is the business identity, not a contact detail, so a
        // customer cannot exist without one.
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['phone' => '']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('phone', $form->errors());
    }

    public function testAnUnparseablePhoneIsReportedAgainstItsField(): void
    {
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['phone' => 'call me']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('phone', $form->errors());
    }

    public function testAPhoneIsNormalisedIntoTheValueObject(): void
    {
        $form = CustomerFormInput::forCreate(
            BranchId::fromInt(1),
            $this->validInput(['phone' => '+966 50 000 0123'])
        );

        $this->assertSame('+966500000123', $form->createCommand()->phone->e164);
    }

    public function testTheDuplicateRuleIsNotAnsweredHere(): void
    {
        // "No two customers at a branch share a number" spans rows and lives in
        // CustomerService. This form cannot see the other rows.
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->validInput());

        $this->assertTrue($form->isValid());
    }

    // ---------------------------------------------------------------------
    // Optional fields
    // ---------------------------------------------------------------------

    public function testAnAbsentEmailBecomesNullNotAnEmptyString(): void
    {
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['email' => '   ']));

        $this->assertNull($form->createCommand()->email);
    }

    public function testAnInvalidEmailIsReportedAgainstItsField(): void
    {
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['email' => 'nope']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('email', $form->errors());
    }

    public function testAbsentNotesAndLanguageBecomeNull(): void
    {
        $command = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->validInput())->createCommand();

        $this->assertNull($command->notes);
        $this->assertNull($command->preferredLanguage);
    }

    public function testAnUncheckedConsentBoxMeansNoConsent(): void
    {
        // A checkbox posts nothing when cleared, so absence must read as false
        // rather than falling back to a default. Consent is a legal fact.
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['marketing_consent' => '']));

        $this->assertFalse($form->createCommand()->marketingConsent);
    }

    public function testACheckedConsentBoxIsCarried(): void
    {
        $form = CustomerFormInput::forCreate(BranchId::fromInt(1), $this->validInput(['marketing_consent' => '1']));

        $this->assertTrue($form->createCommand()->marketingConsent);
    }

    // ---------------------------------------------------------------------
    // Update
    // ---------------------------------------------------------------------

    public function testAValidUpdateProducesTheDetailsCommandPhoneAndConsent(): void
    {
        // One submission, three commands, because the Application layer splits
        // them and this reuses those commands rather than inventing one.
        $form = CustomerFormInput::forUpdate(CustomerId::fromInt(7), $this->validInput(['marketing_consent' => '1']));

        $this->assertTrue($form->isValid());
        $this->assertSame(7, $form->updateCommand()->customerId->toInt());
        $this->assertSame('+966500000123', $form->phone()->e164);
        $this->assertTrue($form->marketingConsent());
    }

    public function testAnEditCanTurnAnIndividualIntoABusiness(): void
    {
        // The aggregate supports the transition explicitly, so the form must
        // offer it rather than freezing the type at creation.
        $form = CustomerFormInput::forUpdate(CustomerId::fromInt(7), $this->businessInput());

        $this->assertInstanceOf(BusinessName::class, $form->updateCommand()->name);
    }

    public function testTheUpdateCommandCarriesNoBranch(): void
    {
        // Structural: a customer belongs to one branch for the life of the
        // record, so the command has no field for one and an edit cannot move
        // them — moving would break the (branch, phone) identity.
        $this->assertFalse(
            property_exists(
                CustomerFormInput::forUpdate(CustomerId::fromInt(7), $this->validInput())->updateCommand(),
                'branchId'
            )
        );
    }

    public function testTheUpdateCommandCarriesNoPhone(): void
    {
        // The phone travels as its own command because it can be refused.
        $this->assertFalse(
            property_exists(
                CustomerFormInput::forUpdate(CustomerId::fromInt(7), $this->validInput())->updateCommand(),
                'phone'
            )
        );
    }

    public function testAnInvalidUpdateRefusesToHandOverAPhone(): void
    {
        $this->expectException(LogicException::class);

        CustomerFormInput::forUpdate(CustomerId::fromInt(7), [])->phone();
    }

    public function testTheFormProducesNoReorderAndNoDeletion(): void
    {
        // Customers have no display order, and removal is deactivation on the
        // list screen (ADR-018).
        foreach (['orderedIdsFrom', 'deleteCommand'] as $method) {
            $this->assertFalse(
                method_exists(CustomerFormInput::class, $method),
                sprintf('%s() must not exist on the customer form.', $method)
            );
        }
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
            'type'       => 'individual',
            'first_name' => 'Mohammed',
            'last_name'  => 'Ali',
            'phone'      => '+966500000123',
        ], $overrides);
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function businessInput(array $overrides = []): array
    {
        return array_merge([
            'type'         => 'business',
            'company_name' => 'Al-Salam Logistics',
            'phone'        => '+966500000123',
        ], $overrides);
    }
}
