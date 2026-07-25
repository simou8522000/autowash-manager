<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Admin\Vehicle;

use AutoWashManager\Admin\Vehicle\VehicleFormInput;
use AutoWashManager\Application\Vehicle\Command\ActivateVehicle;
use AutoWashManager\Application\Vehicle\Command\DeactivateVehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleType;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * The vehicle form's validation behaviour, tested with WordPress unloaded.
 *
 * Same split as every other FormInput suite: the controller does the WordPress
 * half of input handling, this class does the value-object half.
 *
 * The structural assertions carry unusual weight here, because this form's
 * defining property is what it refuses to do: an ordinary save cannot change an
 * owner, cannot answer the duplicate-plate question, and cannot decide whether a
 * model year is plausible.
 *
 * @covers \AutoWashManager\Admin\Vehicle\VehicleFormInput
 */
final class VehicleFormInputTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    public function testAValidSubmissionProducesARegisterCommand(): void
    {
        $form = VehicleFormInput::forCreate($this->validInput());

        $this->assertTrue($form->isValid());

        $command = $form->registerCommand();

        $this->assertSame(10, $command->customerId->toInt());
        $this->assertSame('ABC 1234', $command->plate->display());
        $this->assertSame(VehicleType::Car, $command->type);
    }

    public function testTheRegisterCommandCarriesNoBranch(): void
    {
        // Structural: a vehicle takes its branch from its owner, so there is no
        // field for one and the form cannot state it.
        $this->assertFalse(
            property_exists(VehicleFormInput::forCreate($this->validInput())->registerCommand(), 'branchId')
        );
    }

    public function testAnInvalidSubmissionRefusesToHandOverACommand(): void
    {
        $this->expectException(LogicException::class);

        VehicleFormInput::forCreate([])->registerCommand();
    }

    public function testEveryProblemIsReportedAtOnce(): void
    {
        $form = VehicleFormInput::forCreate([
            'customer_id' => '',
            'plate'       => '',
            'model_year'  => 'last year',
        ]);

        $this->assertCount(3, $form->errors());
    }

    // ---------------------------------------------------------------------
    // Owner selection
    // ---------------------------------------------------------------------

    public function testAMissingOwnerIsReported(): void
    {
        // A vehicle has no branch of its own, so without an owner there is
        // nothing to derive one from.
        $form = VehicleFormInput::forCreate($this->validInput(['customer_id' => '']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('customer_id', $form->errors());
    }

    public function testAnUnusableOwnerIdentifierIsReported(): void
    {
        foreach (['0', '-5', 'nine'] as $bad) {
            $form = VehicleFormInput::forCreate($this->validInput(['customer_id' => $bad]));

            $this->assertFalse($form->isValid(), sprintf('"%s" must be refused.', $bad));
            $this->assertArrayHasKey('customer_id', $form->errors());
        }
    }

    public function testThePreselectedOwnerIsCarriedThrough(): void
    {
        // Arriving from a customer's own row posts their id in a hidden field;
        // it reads exactly as a picked one.
        $command = VehicleFormInput::forCreate($this->validInput(['customer_id' => '42']))->registerCommand();

        $this->assertSame(42, $command->customerId->toInt());
    }

    public function testAnUpdateAsksForNoOwnerAtAll(): void
    {
        // Structural: ownership moves only by transfer, which has its own
        // command and its own domain event.
        $this->assertFalse(
            property_exists(
                VehicleFormInput::forUpdate(VehicleId::fromInt(7), $this->validInput())->updateCommand(),
                'customerId'
            )
        );
    }

    // ---------------------------------------------------------------------
    // Plate
    // ---------------------------------------------------------------------

    public function testAMissingPlateIsReported(): void
    {
        $form = VehicleFormInput::forCreate($this->validInput(['plate' => '']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('plate', $form->errors());
    }

    public function testAWhitespaceOnlyPlateIsTreatedAsMissing(): void
    {
        $form = VehicleFormInput::forCreate($this->validInput(['plate' => '   ']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('plate', $form->errors());
    }

    public function testAnUnparseablePlateIsReportedAgainstItsField(): void
    {
        $form = VehicleFormInput::forCreate($this->validInput(['plate' => str_repeat('A', 25)]));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('plate', $form->errors());
    }

    public function testThePlateIsConvertedIntoTheValueObject(): void
    {
        $command = VehicleFormInput::forCreate($this->validInput(['plate' => 'abc-1234']))->registerCommand();

        // Normalisation is the value object's business; the form only converts.
        $this->assertSame('ABC1234', $command->plate->comparable());
    }

    public function testTheDuplicatePlateRuleIsNotAnsweredHere(): void
    {
        // "No two ACTIVE vehicles at a branch share a plate" spans rows, needs
        // the normalised plate and has an active-only qualifier this class
        // cannot evaluate. It lives in VehicleService.
        $form = VehicleFormInput::forCreate($this->validInput());

        $this->assertTrue($form->isValid());
    }

    public function testAnEditProducesASeparatePlateCommand(): void
    {
        // The plate is split from the details because it is the one field that
        // can be refused.
        $form = VehicleFormInput::forUpdate(VehicleId::fromInt(7), $this->validInput());

        $command = $form->plateCommand(VehicleId::fromInt(7));

        $this->assertSame(7, $command->vehicleId->toInt());
        $this->assertSame('ABC 1234', $command->plate->display());
    }

    public function testTheUpdateCommandCarriesNoPlate(): void
    {
        $this->assertFalse(
            property_exists(
                VehicleFormInput::forUpdate(VehicleId::fromInt(7), $this->validInput())->updateCommand(),
                'plate'
            )
        );
    }

    public function testAnInvalidEditRefusesToHandOverAPlate(): void
    {
        $this->expectException(LogicException::class);

        VehicleFormInput::forUpdate(VehicleId::fromInt(7), [])->plateCommand(VehicleId::fromInt(7));
    }

    // ---------------------------------------------------------------------
    // Update
    // ---------------------------------------------------------------------

    public function testAValidUpdateProducesTheDetailsCommand(): void
    {
        $form = VehicleFormInput::forUpdate(VehicleId::fromInt(7), $this->validInput([
            'type'       => 'suv',
            'vin'        => '1HGCM82633A004352',
            'make'       => 'Toyota',
            'model'      => 'Land Cruiser',
            'model_year' => '2021',
            'color'      => 'White',
            'notes'      => 'Fleet vehicle.',
        ]));

        $this->assertTrue($form->isValid());

        $command = $form->updateCommand();

        $this->assertSame(7, $command->vehicleId->toInt());
        $this->assertSame(VehicleType::Suv, $command->type);
        $this->assertSame('1HGCM82633A004352', $command->vin);
        $this->assertSame('Toyota', $command->make);
        $this->assertSame('Land Cruiser', $command->model);
        $this->assertSame(2021, $command->modelYear);
        $this->assertSame('White', $command->color);
        $this->assertSame('Fleet vehicle.', $command->notes);
    }

    public function testAnInvalidUpdateRefusesToHandOverACommand(): void
    {
        $this->expectException(LogicException::class);

        VehicleFormInput::forUpdate(VehicleId::fromInt(7), [])->updateCommand();
    }

    // ---------------------------------------------------------------------
    // Type
    // ---------------------------------------------------------------------

    public function testEachTypeIsCarried(): void
    {
        foreach (VehicleType::cases() as $type) {
            $command = VehicleFormInput::forCreate($this->validInput(['type' => $type->value]))->registerCommand();

            $this->assertSame($type, $command->type);
        }
    }

    public function testAnUnknownTypeFallsBackToOther(): void
    {
        // The enum's own catch-all, and a safer reading of a tampered field than
        // guessing at Car.
        $command = VehicleFormInput::forCreate($this->validInput(['type' => 'spaceship']))->registerCommand();

        $this->assertSame(VehicleType::Other, $command->type);
    }

    // ---------------------------------------------------------------------
    // Optional fields and null handling
    // ---------------------------------------------------------------------

    public function testAbsentOptionalFieldsBecomeNullNotEmptyStrings(): void
    {
        $command = VehicleFormInput::forCreate($this->validInput())->registerCommand();

        $this->assertNull($command->vin);
        $this->assertNull($command->make);
        $this->assertNull($command->model);
        $this->assertNull($command->modelYear);
        $this->assertNull($command->color);
        $this->assertNull($command->notes);
    }

    public function testWhitespaceOnlyOptionalFieldsBecomeNull(): void
    {
        $command = VehicleFormInput::forCreate($this->validInput([
            'make'  => '   ',
            'color' => ' ',
            'notes' => '  ',
        ]))->registerCommand();

        $this->assertNull($command->make);
        $this->assertNull($command->color);
        $this->assertNull($command->notes);
    }

    public function testClearingAFieldOnAnEditIsARealChange(): void
    {
        // Null means "not held" rather than "leave it alone"; the aggregate
        // records the removal.
        $command = VehicleFormInput::forUpdate(VehicleId::fromInt(7), $this->validInput(['make' => '']))
            ->updateCommand();

        $this->assertNull($command->make);
    }

    // ---------------------------------------------------------------------
    // Model year
    // ---------------------------------------------------------------------

    public function testAnAbsentYearIsNullNotZero(): void
    {
        $command = VehicleFormInput::forCreate($this->validInput(['model_year' => '']))->registerCommand();

        $this->assertNull($command->modelYear);
    }

    public function testANonNumericYearIsReported(): void
    {
        foreach (['last year', '20x1', '2021.5', '-2021'] as $bad) {
            $form = VehicleFormInput::forCreate($this->validInput(['model_year' => $bad]));

            $this->assertFalse($form->isValid(), sprintf('"%s" must be refused.', $bad));
            $this->assertArrayHasKey('model_year', $form->errors());
        }
    }

    public function testWhichYearsArePlausibleIsLeftToTheAggregate(): void
    {
        // The form only insists it is a whole number. That 1200 is too early is
        // the aggregate's rule, and duplicating it here would create a second
        // copy that could drift.
        $form = VehicleFormInput::forCreate($this->validInput(['model_year' => '1200']));

        $this->assertTrue($form->isValid());
        $this->assertSame(1200, $form->registerCommand()->modelYear);
    }

    // ---------------------------------------------------------------------
    // Transfer
    // ---------------------------------------------------------------------

    public function testATransferCommandIsBuiltFromTheNewOwner(): void
    {
        $command = VehicleFormInput::transferCommand(VehicleId::fromInt(7), ['new_owner_id' => '11']);

        $this->assertNotNull($command);
        $this->assertSame(7, $command->vehicleId->toInt());
        $this->assertSame(11, $command->newOwnerId->toInt());
    }

    public function testATransferWithoutANewOwnerYieldsNoCommand(): void
    {
        // The controller reports that; this class does not know how to flash.
        foreach ([[], ['new_owner_id' => ''], ['new_owner_id' => '0'], ['new_owner_id' => 'x']] as $input) {
            $this->assertNull(VehicleFormInput::transferCommand(VehicleId::fromInt(7), $input));
        }
    }

    public function testTheTransferCommandCarriesNoBranch(): void
    {
        // Structural: the service reads the new owner's branch from the loaded
        // customer, so a request cannot assert the thing being verified.
        $command = VehicleFormInput::transferCommand(VehicleId::fromInt(7), ['new_owner_id' => '11']);

        $this->assertNotNull($command);
        $this->assertFalse(property_exists($command, 'branchId'));
    }

    // ---------------------------------------------------------------------
    // Status
    // ---------------------------------------------------------------------

    public function testActivateProducesAnActivateCommand(): void
    {
        $this->assertInstanceOf(
            ActivateVehicle::class,
            VehicleFormInput::statusCommand(VehicleId::fromInt(7), 'activate')
        );
    }

    public function testAnythingElseDeactivates(): void
    {
        // The safe reading of a tampered field: deactivating is reversible,
        // returning to service can be refused.
        foreach (['deactivate', '', 'nonsense'] as $action) {
            $this->assertInstanceOf(
                DeactivateVehicle::class,
                VehicleFormInput::statusCommand(VehicleId::fromInt(7), $action)
            );
        }
    }

    // ---------------------------------------------------------------------
    // Absent by design
    // ---------------------------------------------------------------------

    public function testTheFormProducesNoReorderAndNoDeletion(): void
    {
        foreach (['orderedIdsFrom', 'deleteCommand'] as $method) {
            $this->assertFalse(
                method_exists(VehicleFormInput::class, $method),
                sprintf('%s() must not exist on the vehicle form.', $method)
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
            'customer_id' => '10',
            'plate'       => 'ABC 1234',
            'type'        => 'car',
        ], $overrides);
    }
}
