<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Vehicle;

use AutoWashManager\Application\Vehicle\Command\ActivateVehicle;
use AutoWashManager\Application\Vehicle\Command\ChangeVehiclePlate;
use AutoWashManager\Application\Vehicle\Command\DeactivateVehicle;
use AutoWashManager\Application\Vehicle\Command\RegisterVehicle;
use AutoWashManager\Application\Vehicle\Command\TransferVehicleOwnership;
use AutoWashManager\Application\Vehicle\Command\UpdateVehicleDetails;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleType;
use LogicException;

/**
 * Turns a sanitised vehicle submission into commands, or into field errors.
 *
 * THE WIDEST FORM IN THE PROJECT — nine fields — and the only one that produces
 * commands for two different screens: the edit form's save, and the separate
 * transfer and status actions. All six Vehicle commands are built here rather
 * than in the controller, so the whole of that construction stays testable with
 * WordPress unloaded.
 *
 * ONE FORM, TWO COMMANDS ON EDIT. The Application layer deliberately splits the
 * plate from the descriptive details, and those commands are reused rather than
 * merged. The plate is separate because it is the one field that can be refused.
 *
 * THE OWNER IS SET ONCE, AT REGISTRATION. forUpdate() produces no owner-bearing
 * command at all: moving a car between customers is a transfer, it emits its own
 * domain event, and it must never be an accident of saving a colour correction.
 * TransferVehicleOwnership is built by its own factory for its own POST action.
 *
 * THE DUPLICATE-PLATE RULE IS NOT ANSWERED HERE. "No two ACTIVE vehicles at a
 * branch share a plate" spans rows, needs the normalised plate, and has an
 * active-only qualifier this class cannot evaluate — it lives in VehicleService
 * behind the repository's activePlateExists() seam. This form cannot see the
 * other rows and must not pretend to.
 *
 * NEITHER IS THE MODEL-YEAR RANGE. The form insists only that a year is a whole
 * number; that 1200 is too early is the aggregate's rule, and duplicating it here
 * would create a second copy that could drift.
 *
 * DELIBERATELY FREE OF WORDPRESS, like every other FormInput: the controller does
 * the unslashing and sanitising, this does the value-object conversion.
 */
final class VehicleFormInput
{
    /**
     * @param array<string, string> $errors Field name => message.
     */
    private function __construct(
        private readonly array $errors,
        private readonly ?RegisterVehicle $registerCommand = null,
        private readonly ?UpdateVehicleDetails $updateCommand = null,
        private readonly ?PlateNumber $plate = null,
    ) {
    }

    /**
     * @param array<string, string> $input Already sanitised.
     */
    public static function forCreate(array $input): self
    {
        $errors = [];

        $owner = self::owner($input, $errors);
        $plate = self::plate($input, $errors);
        $year  = self::modelYear($input, $errors);

        if ($errors !== [] || null === $owner || null === $plate) {
            return new self($errors);
        }

        return new self($errors, new RegisterVehicle(
            customerId: $owner,
            plate: $plate,
            type: self::type($input),
            vin: self::optionalText($input, 'vin'),
            make: self::optionalText($input, 'make'),
            model: self::optionalText($input, 'model'),
            modelYear: $year,
            color: self::optionalText($input, 'color'),
            notes: self::optionalText($input, 'notes'),
        ));
    }

    /**
     * @param array<string, string> $input Already sanitised.
     */
    public static function forUpdate(VehicleId $vehicleId, array $input): self
    {
        $errors = [];

        $plate = self::plate($input, $errors);
        $year  = self::modelYear($input, $errors);

        if ($errors !== [] || null === $plate) {
            return new self($errors);
        }

        return new self(
            $errors,
            null,
            new UpdateVehicleDetails(
                vehicleId: $vehicleId,
                type: self::type($input),
                vin: self::optionalText($input, 'vin'),
                make: self::optionalText($input, 'make'),
                model: self::optionalText($input, 'model'),
                modelYear: $year,
                color: self::optionalText($input, 'color'),
                notes: self::optionalText($input, 'notes'),
            ),
            $plate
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

    public function registerCommand(): RegisterVehicle
    {
        return $this->registerCommand ?? throw new LogicException('No register command; check isValid() first.');
    }

    public function updateCommand(): UpdateVehicleDetails
    {
        return $this->updateCommand ?? throw new LogicException('No update command; check isValid() first.');
    }

    /**
     * The plate an edit submitted, for ChangeVehiclePlate.
     */
    public function plateCommand(VehicleId $vehicleId): ChangeVehiclePlate
    {
        return new ChangeVehiclePlate(
            $vehicleId,
            $this->plate ?? throw new LogicException('No plate; check isValid() first.')
        );
    }

    /**
     * The transfer a separate POST submitted.
     *
     * Returns null when no usable owner was named, so the controller can report
     * that without this class knowing how to flash a notice. Whether the new
     * owner exists, and whether they are at the same branch, are questions only
     * VehicleService can answer.
     *
     * @param array<string, string> $input Already sanitised.
     */
    public static function transferCommand(VehicleId $vehicleId, array $input): ?TransferVehicleOwnership
    {
        $owner = self::customerId($input, 'new_owner_id');

        return null === $owner ? null : new TransferVehicleOwnership($vehicleId, $owner);
    }

    /**
     * The status change a row action submitted.
     *
     * Anything that is not an explicit "activate" deactivates, which is the safe
     * reading of a tampered field: taking a vehicle off the roster is reversible,
     * and putting one back can be refused.
     */
    public static function statusCommand(
        VehicleId $vehicleId,
        string $action
    ): ActivateVehicle|DeactivateVehicle {
        return 'activate' === $action
            ? new ActivateVehicle($vehicleId)
            : new DeactivateVehicle($vehicleId);
    }

    // -----------------------------------------------------------------------
    // Field readers
    // -----------------------------------------------------------------------

    /**
     * The owner is required and cannot be changed later by this form: a vehicle
     * has no branch of its own, so without an owner there is nothing to derive
     * one from.
     *
     * @param array<string, string> $input
     * @param array<string, string> $errors
     */
    private static function owner(array $input, array &$errors): ?CustomerId
    {
        $owner = self::customerId($input, 'customer_id');

        if (null === $owner) {
            $errors['customer_id'] = 'An owner is required.';
        }

        return $owner;
    }

    /**
     * @param array<string, string> $input
     * @param array<string, string> $errors
     */
    private static function plate(array $input, array &$errors): ?PlateNumber
    {
        $value = self::text($input, 'plate');

        if ('' === $value) {
            $errors['plate'] = 'Plate number is required.';

            return null;
        }

        try {
            return PlateNumber::fromString($value);
        } catch (InvalidValueException $e) {
            $errors['plate'] = $e->getMessage();

            return null;
        }
    }

    /**
     * @param array<string, string> $input
     * @param array<string, string> $errors
     */
    private static function modelYear(array $input, array &$errors): ?int
    {
        $value = self::text($input, 'model_year');

        if ('' === $value) {
            return null;
        }

        if (1 !== preg_match('/^\d+$/', $value)) {
            $errors['model_year'] = 'Model year must be a whole number.';

            return null;
        }

        // Which years are plausible is the aggregate's rule, not this one's.
        return (int) $value;
    }

    /**
     * Anything unrecognised is Other, which is the enum's own catch-all and the
     * safer reading of a tampered field than guessing at Car.
     *
     * @param array<string, string> $input
     */
    private static function type(array $input): VehicleType
    {
        return VehicleType::tryFrom(self::text($input, 'type')) ?? VehicleType::Other;
    }

    /**
     * @param array<string, string> $input
     */
    private static function customerId(array $input, string $key): ?CustomerId
    {
        $raw = (int) self::text($input, $key);

        if ($raw < 1) {
            return null;
        }

        try {
            return CustomerId::fromInt($raw);
        } catch (InvalidValueException) {
            return null;
        }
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
