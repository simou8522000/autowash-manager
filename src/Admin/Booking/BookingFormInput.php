<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Booking;

use AutoWashManager\Application\Booking\Command\CancelBooking;
use AutoWashManager\Application\Booking\Command\CompleteBooking;
use AutoWashManager\Application\Booking\Command\MarkBookingNoShow;
use AutoWashManager\Application\Booking\Command\RescheduleBooking;
use AutoWashManager\Application\Booking\Command\StartBooking;
use AutoWashManager\Application\ServiceCatalog\RequestedService;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Timezone;
use AutoWashManager\Domain\Vehicle\VehicleId;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

/**
 * Turns a sanitised booking submission into commands, or into field errors.
 *
 * THIS CLASS OWNS THE TIMEZONE BOUNDARY, and that is its most important job. An
 * operator types "2026-08-01" and "09:00" meaning nine in the morning at their
 * branch. The Domain and the Application layer are UTC-only — BookingService
 * normalises every instant it is given and the aggregate stores UTC throughout —
 * so the conversion has to happen exactly once, somewhere, and this is the only
 * place with both the branch's timezone and the operator's raw input. Getting it
 * wrong silently books the wrong hour, which is why it is here rather than spread
 * across a controller and a view.
 *
 * IT DOES NOT PRODUCE RegisterBooking. That command needs BookingLine snapshots,
 * and only BookingLineAssembler may build those — it reads live catalogue prices
 * and freezes them, which requires a repository this class must never touch. So
 * this class produces the REQUEST (a list of RequestedService plus a UTC start),
 * the controller hands that to the assembler, and the assembled lines become the
 * command. That split is what keeps the form free of the catalogue.
 *
 * NEITHER DOES IT PRODUCE ReplaceBookingLines, for the same reason: its lines are
 * assembled too.
 *
 * WHAT IT DOES PRODUCE DIRECTLY: RescheduleBooking, and the four lifecycle
 * commands, because none of those needs anything but an id and — for a reschedule
 * — an instant.
 *
 * LIFECYCLE LEGALITY IS NOT DECIDED HERE. Which actions a booking may take comes
 * from BookingStatus::allowedTransitions(), the aggregate's own table, consulted
 * rather than copied. An unrecognised action yields null and the controller
 * reports it; it never falls through to a default that would cancel a booking
 * somebody meant to start.
 *
 * DELIBERATELY FREE OF WORDPRESS, like every other FormInput: the controller does
 * the unslashing and sanitising, this does the value-object conversion.
 */
final class BookingFormInput
{
    /**
     * @param array<string, string>  $errors    Field name => message.
     * @param list<RequestedService> $requested Chosen services, in the submitted order.
     */
    private function __construct(
        private readonly array $errors,
        private readonly ?CustomerId $customerId = null,
        private readonly ?VehicleId $vehicleId = null,
        private readonly ?DateTimeImmutable $startUtc = null,
        private readonly array $requested = [],
        private readonly ?string $notes = null,
    ) {
    }

    /**
     * A new booking: owner, vehicle, when, and what.
     *
     * @param array<string, string>     $input     Already sanitised.
     * @param array<int|string, string> $positions Service id => requested quantity.
     */
    public static function forCreate(Timezone $branchTimezone, array $input, array $positions): self
    {
        $errors = [];

        $customerId = self::parseCustomerId($input, $errors);
        $vehicleId  = self::parseVehicleId($input, $errors);
        $startUtc   = self::parseStartUtc($branchTimezone, $input, $errors);
        $requested  = self::parseRequestedServices($positions, $errors);

        if ($errors !== [] || null === $customerId || null === $vehicleId || null === $startUtc) {
            return new self($errors);
        }

        return new self(
            $errors,
            $customerId,
            $vehicleId,
            $startUtc,
            $requested,
            self::optionalText($input, 'notes')
        );
    }

    /**
     * A change to an existing booking's line-up.
     *
     * @param array<int|string, string> $positions Service id => requested quantity.
     */
    public static function forLines(array $positions): self
    {
        $errors    = [];
        $requested = self::parseRequestedServices($positions, $errors);

        return new self($errors, null, null, null, $requested);
    }

    /**
     * A move to a new start time, expressed in the branch's timezone.
     *
     * @param array<string, string> $input Already sanitised.
     */
    public static function forReschedule(Timezone $branchTimezone, array $input): self
    {
        $errors   = [];
        $startUtc = self::parseStartUtc($branchTimezone, $input, $errors);

        return new self($errors, null, null, $startUtc);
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

    public function customerId(): CustomerId
    {
        return $this->customerId ?? throw new LogicException('No customer; check isValid() first.');
    }

    public function vehicleId(): VehicleId
    {
        return $this->vehicleId ?? throw new LogicException('No vehicle; check isValid() first.');
    }

    /**
     * The start the operator chose, already converted to UTC.
     */
    public function startUtc(): DateTimeImmutable
    {
        return $this->startUtc ?? throw new LogicException('No start; check isValid() first.');
    }

    /**
     * The chosen services, for BookingLineAssembler.
     *
     * @return list<RequestedService>
     */
    public function requestedServices(): array
    {
        return $this->requested;
    }

    public function notes(): ?string
    {
        return $this->notes;
    }

    public function rescheduleCommand(BookingId $bookingId): RescheduleBooking
    {
        return new RescheduleBooking($bookingId, $this->startUtc());
    }

    /**
     * The lifecycle command an action names, or null when it is not a legal move
     * from the booking's current status.
     *
     * LEGALITY COMES FROM THE AGGREGATE'S OWN TABLE. The action is mapped to the
     * status it targets, and BookingStatus::canTransitionTo() decides. Nothing
     * here restates which transitions exist, so this cannot drift from the
     * aggregate — and an unknown action maps to no status and is refused rather
     * than defaulting to something destructive.
     */
    public static function statusCommand(
        BookingId $bookingId,
        BookingStatus $current,
        string $action
    ): StartBooking|CompleteBooking|CancelBooking|MarkBookingNoShow|null {
        $target = self::targetStatus($action);

        if (null === $target || !$current->canTransitionTo($target)) {
            return null;
        }

        return match ($target) {
            BookingStatus::InProgress => new StartBooking($bookingId),
            BookingStatus::Completed  => new CompleteBooking($bookingId),
            BookingStatus::Cancelled  => new CancelBooking($bookingId),
            BookingStatus::NoShow     => new MarkBookingNoShow($bookingId),
            BookingStatus::Scheduled  => null,
        };
    }

    /**
     * The status an action name targets, or null when the name is not one.
     */
    public static function targetStatus(string $action): ?BookingStatus
    {
        return match ($action) {
            'start'    => BookingStatus::InProgress,
            'complete' => BookingStatus::Completed,
            'cancel'   => BookingStatus::Cancelled,
            'no_show'  => BookingStatus::NoShow,
            default    => null,
        };
    }

    /**
     * The action name that reaches a status — the inverse of targetStatus(), used
     * by the view to render one button per legal transition.
     */
    public static function actionFor(BookingStatus $target): ?string
    {
        return match ($target) {
            BookingStatus::InProgress => 'start',
            BookingStatus::Completed  => 'complete',
            BookingStatus::Cancelled  => 'cancel',
            BookingStatus::NoShow     => 'no_show',
            BookingStatus::Scheduled  => null,
        };
    }

    // -----------------------------------------------------------------------
    // Field readers
    // -----------------------------------------------------------------------

    /**
     * Combines the submitted date and time, reads them AS THE BRANCH'S LOCAL
     * TIME, then converts to UTC.
     *
     * Both halves are validated strictly rather than handed to a permissive
     * parser: DateTimeImmutable would happily accept "next tuesday" and a typo
     * that produced a plausible-but-wrong instant would book the wrong slot.
     * Whether the result is in the past is BookingService's rule, not this one's.
     *
     * @param array<string, string> $input
     * @param array<string, string> $errors
     */
    private static function parseStartUtc(
        Timezone $branchTimezone,
        array $input,
        array &$errors
    ): ?DateTimeImmutable {
        $date = self::text($input, 'date');
        $time = self::text($input, 'time');

        if ('' === $date) {
            $errors['date'] = 'A date is required.';
        }

        if ('' === $time) {
            $errors['time'] = 'A time is required.';
        }

        if ('' === $date || '' === $time) {
            return null;
        }

        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $errors['date'] = 'Use the date format YYYY-MM-DD.';

            return null;
        }

        if (1 !== preg_match('/^\d{2}:\d{2}$/', $time)) {
            $errors['time'] = 'Use the time format HH:MM.';

            return null;
        }

        $local = DateTimeImmutable::createFromFormat(
            'Y-m-d H:i',
            $date . ' ' . $time,
            $branchTimezone->toDateTimeZone()
        );

        // createFromFormat returns false on an impossible date, and rolls over a
        // near miss like 2026-02-30 into March — so the round trip is compared
        // rather than trusted.
        if (false === $local || $local->format('Y-m-d H:i') !== $date . ' ' . $time) {
            $errors['date'] = 'That is not a real date and time.';

            return null;
        }

        return $local->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * The chosen services and how many of each.
     *
     * A quantity of zero means "not chosen" and is skipped, which is what lets one
     * checkbox-free form both add and remove lines. That a booking needs at least
     * one line is the aggregate's rule; an empty request is reported here only
     * because an operator who selected nothing deserves a clearer message than the
     * aggregate's.
     *
     * @param array<int|string, string> $positions
     * @param array<string, string>     $errors
     *
     * @return list<RequestedService>
     */
    private static function parseRequestedServices(array $positions, array &$errors): array
    {
        $requested = [];

        foreach ($positions as $id => $quantity) {
            $serviceId = (int) $id;
            $raw       = trim($quantity);

            if ($serviceId < 1 || '' === $raw || '0' === $raw) {
                continue;
            }

            if (1 !== preg_match('/^\d+$/', $raw)) {
                $errors['services'] = 'Quantities must be whole numbers.';

                return [];
            }

            try {
                $requested[] = new RequestedService(ServiceId::fromInt($serviceId), (int) $raw);
            } catch (InvalidValueException) {
                continue;
            }
        }

        if ([] === $requested && !isset($errors['services'])) {
            $errors['services'] = 'Choose at least one service.';
        }

        return $requested;
    }

    /**
     * @param array<string, string> $input
     * @param array<string, string> $errors
     */
    private static function parseCustomerId(array $input, array &$errors): ?CustomerId
    {
        $raw = (int) self::text($input, 'customer_id');

        if ($raw < 1) {
            $errors['customer_id'] = 'A customer is required.';

            return null;
        }

        try {
            return CustomerId::fromInt($raw);
        } catch (InvalidValueException) {
            $errors['customer_id'] = 'A customer is required.';

            return null;
        }
    }

    /**
     * @param array<string, string> $input
     * @param array<string, string> $errors
     */
    private static function parseVehicleId(array $input, array &$errors): ?VehicleId
    {
        $raw = (int) self::text($input, 'vehicle_id');

        if ($raw < 1) {
            $errors['vehicle_id'] = 'A vehicle is required.';

            return null;
        }

        try {
            return VehicleId::fromInt($raw);
        } catch (InvalidValueException) {
            $errors['vehicle_id'] = 'A vehicle is required.';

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
