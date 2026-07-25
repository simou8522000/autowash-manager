<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Admin\ServiceCatalog;

use AutoWashManager\Admin\ServiceCatalog\ServiceFormInput;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\Shared\Currency;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * The catalogue form's validation behaviour, tested with WordPress unloaded.
 *
 * Same split as BranchFormInputTest: the controller does the WordPress half of
 * input handling, this class does the value-object half, and that is what makes
 * every branch of the form's behaviour assertable.
 *
 * The money assertions carry most of the weight. A price is the one field here
 * where being quietly wrong costs real revenue, and Money's exponent rules are
 * currency-dependent — so they are exercised against a two-decimal and a
 * zero-decimal currency rather than assumed.
 *
 * @covers \AutoWashManager\Admin\ServiceCatalog\ServiceFormInput
 */
final class ServiceFormInputTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    public function testAValidSubmissionProducesACreateCommand(): void
    {
        $form = ServiceFormInput::forCreate(BranchId::fromInt(1), $this->sar(), $this->validInput());

        $this->assertTrue($form->isValid());

        $command = $form->createCommand();

        $this->assertSame(1, $command->branchId->toInt());
        $this->assertSame('Exterior Wash', $command->name);
        $this->assertSame(7500, $command->price->minorUnits);
        $this->assertSame('SAR', $command->price->currency->code);
        $this->assertSame(30, $command->durationMinutes);
        $this->assertTrue($command->isPublic);
    }

    public function testTheServiceIsPricedInTheCurrencyItWasGiven(): void
    {
        // The branch's currency is authoritative and supplied by the caller; the
        // form never reads it from the request.
        $form = ServiceFormInput::forCreate(BranchId::fromInt(1), $this->jpy(), $this->validInput(['price' => '750']));

        $this->assertSame('JPY', $form->createCommand()->price->currency->code);
        $this->assertSame(750, $form->createCommand()->price->minorUnits);
    }

    public function testAMissingNameIsReported(): void
    {
        $form = ServiceFormInput::forCreate(BranchId::fromInt(1), $this->sar(), $this->validInput(['name' => '']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('name', $form->errors());
    }

    public function testEveryProblemIsReportedAtOnce(): void
    {
        $form = ServiceFormInput::forCreate(BranchId::fromInt(1), $this->sar(), [
            'name'             => '',
            'price'            => '',
            'duration_minutes' => '',
        ]);

        $this->assertCount(3, $form->errors());
    }

    public function testAnInvalidSubmissionRefusesToHandOverACommand(): void
    {
        $this->expectException(LogicException::class);

        ServiceFormInput::forCreate(BranchId::fromInt(1), $this->sar(), [])->createCommand();
    }

    // ---------------------------------------------------------------------
    // Price
    // ---------------------------------------------------------------------

    public function testAPriceIsParsedAsADecimalStringNotAFloat(): void
    {
        // 25.50 through a float parameter can already be 25.499999999999996.
        $form = ServiceFormInput::forCreate(
            BranchId::fromInt(1),
            $this->sar(),
            $this->validInput(['price' => '25.50'])
        );

        $this->assertSame(2550, $form->createCommand()->price->minorUnits);
    }

    public function testAMissingPriceIsReported(): void
    {
        $form = ServiceFormInput::forCreate(BranchId::fromInt(1), $this->sar(), $this->validInput(['price' => '']));

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('price', $form->errors());
    }

    public function testAnUnparseablePriceIsReportedAgainstItsField(): void
    {
        foreach (['abc', '75,00', '75.00.00', '-'] as $bad) {
            $form = ServiceFormInput::forCreate(
                BranchId::fromInt(1),
                $this->sar(),
                $this->validInput(['price' => $bad])
            );

            $this->assertFalse($form->isValid(), sprintf('"%s" must be refused.', $bad));
            $this->assertArrayHasKey('price', $form->errors());
        }
    }

    public function testTooManyDecimalPlacesForTheCurrencyIsRefused(): void
    {
        // Money treats this as an error rather than rounding, because silently
        // discarding a digit from a price is only noticed in an invoice dispute.
        $form = ServiceFormInput::forCreate(
            BranchId::fromInt(1),
            $this->sar(),
            $this->validInput(['price' => '75.005'])
        );

        $this->assertFalse($form->isValid());
        $this->assertStringContainsString('decimal place', $form->errors()['price']);
    }

    public function testAZeroDecimalCurrencyRefusesADecimalPrice(): void
    {
        // 1000 yen is 1000 minor units, not 100000. A form that accepted "750.50"
        // for JPY would be storing a price the currency cannot express.
        $form = ServiceFormInput::forCreate(
            BranchId::fromInt(1),
            $this->jpy(),
            $this->validInput(['price' => '750.50'])
        );

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('price', $form->errors());
    }

    public function testAZeroPriceIsAllowed(): void
    {
        // A complimentary rewash is a real service, and refusing it here would
        // be a business rule the domain never stated.
        $form = ServiceFormInput::forCreate(BranchId::fromInt(1), $this->sar(), $this->validInput(['price' => '0']));

        $this->assertTrue($form->isValid());
        $this->assertSame(0, $form->createCommand()->price->minorUnits);
    }

    // ---------------------------------------------------------------------
    // Duration
    // ---------------------------------------------------------------------

    public function testANonNumericDurationIsReported(): void
    {
        $form = ServiceFormInput::forCreate(
            BranchId::fromInt(1),
            $this->sar(),
            $this->validInput(['duration_minutes' => 'half an hour'])
        );

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('duration_minutes', $form->errors());
    }

    public function testHowShortAServiceMayBeIsLeftToTheAggregate(): void
    {
        // The form only insists it is a whole number. That zero is too short is
        // the aggregate's rule, and duplicating it here would create a second
        // copy that could drift.
        $form = ServiceFormInput::forCreate(
            BranchId::fromInt(1),
            $this->sar(),
            $this->validInput(['duration_minutes' => '0'])
        );

        $this->assertTrue($form->isValid());
        $this->assertSame(0, $form->createCommand()->durationMinutes);
    }

    // ---------------------------------------------------------------------
    // Optional fields
    // ---------------------------------------------------------------------

    public function testAnAbsentDescriptionBecomesNullNotAnEmptyString(): void
    {
        $form = ServiceFormInput::forCreate(
            BranchId::fromInt(1),
            $this->sar(),
            $this->validInput(['description' => '   '])
        );

        $this->assertNull($form->createCommand()->description);
    }

    public function testAnUncheckedVisibilityBoxMeansInternal(): void
    {
        // A checkbox posts nothing when cleared, so absence must read as false
        // rather than falling back to the default.
        $form = ServiceFormInput::forCreate(BranchId::fromInt(1), $this->sar(), $this->validInput(['is_public' => '']));

        $this->assertFalse($form->createCommand()->isPublic);
    }

    // ---------------------------------------------------------------------
    // Update
    // ---------------------------------------------------------------------

    public function testAValidUpdateProducesTheDetailsCommandPriceAndVisibility(): void
    {
        // One submission, three commands, because the Application layer splits
        // them and this reuses those commands rather than inventing one.
        $form = ServiceFormInput::forUpdate(ServiceId::fromInt(7), $this->sar(), $this->validInput());

        $this->assertTrue($form->isValid());
        $this->assertSame(7, $form->updateCommand()->serviceId->toInt());
        $this->assertSame(7500, $form->price()->minorUnits);
        $this->assertTrue($form->isPublic());
    }

    public function testTheUpdateCommandCarriesNoBranch(): void
    {
        // Structural: a service belongs to one branch for life, so the command
        // has no field for one and an edit cannot move it.
        $this->assertFalse(
            property_exists(
                ServiceFormInput::forUpdate(ServiceId::fromInt(7), $this->sar(), $this->validInput())
                    ->updateCommand(),
                'branchId'
            )
        );
    }

    public function testAnInvalidUpdateRefusesToHandOverAPrice(): void
    {
        $this->expectException(LogicException::class);

        ServiceFormInput::forUpdate(ServiceId::fromInt(7), $this->sar(), [])->price();
    }

    // ---------------------------------------------------------------------
    // Reorder
    // ---------------------------------------------------------------------

    public function testPositionsBecomeAnOrderedListOfIdentifiers(): void
    {
        $ordered = ServiceFormInput::orderedIdsFrom([5 => '2', 9 => '0', 3 => '1']);

        $this->assertSame([9, 3, 5], array_map(static fn ($id): int => $id->toInt(), $ordered));
    }

    public function testEqualPositionsKeepTheOrderTheyArrivedIn(): void
    {
        // A submission that numbers everything the same should change nothing,
        // not shuffle the catalogue.
        $ordered = ServiceFormInput::orderedIdsFrom([4 => '1', 5 => '1', 6 => '1']);

        $this->assertSame([4, 5, 6], array_map(static fn ($id): int => $id->toInt(), $ordered));
    }

    public function testUnusableIdentifiersAreDropped(): void
    {
        // A tampered or malformed key must not become a lookup.
        $ordered = ServiceFormInput::orderedIdsFrom([0 => '1', -3 => '2', 7 => '3']);

        $this->assertSame([7], array_map(static fn ($id): int => $id->toInt(), $ordered));
    }

    public function testAnEmptySubmissionYieldsAnEmptyOrder(): void
    {
        $this->assertSame([], ServiceFormInput::orderedIdsFrom([]));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function sar(): Currency
    {
        return Currency::fromCode('SAR');
    }

    private function jpy(): Currency
    {
        return Currency::fromCode('JPY');
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function validInput(array $overrides = []): array
    {
        return array_merge([
            'name'             => 'Exterior Wash',
            'price'            => '75.00',
            'duration_minutes' => '30',
            'description'      => 'A quick outside clean.',
            'is_public'        => '1',
        ], $overrides);
    }
}
