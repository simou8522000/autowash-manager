<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Vehicle;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Vehicle\Event\VehicleActivated;
use AutoWashManager\Domain\Vehicle\Event\VehicleCreated;
use AutoWashManager\Domain\Vehicle\Event\VehicleDeactivated;
use AutoWashManager\Domain\Vehicle\Event\VehicleOwnershipTransferred;
use AutoWashManager\Domain\Vehicle\Event\VehicleUpdated;
use AutoWashManager\Domain\Vehicle\Exception\OwnershipTransferException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A customer's vehicle. Aggregate root.
 *
 * IDENTITY. VehicleId is the ONLY identity. The plate is a business lookup key,
 * not identity: plates are renewed, personalised and transferred between cars,
 * and a plate-as-key would cascade through every booking. Because the id is
 * stable, plate edits and ownership transfers never orphan a booking — which is
 * the whole reason for a surrogate key.
 *
 * TWO IMMUTABLE-BY-RULE RELATIONS.
 *   - Branch is immutable. A vehicle belongs to one branch for life (= its
 *     owner's branch). There is no method to change it.
 *   - Customer changes ONLY through transferOwnership(). Direct id mutation is
 *     impossible: customerId is private and no setter exists. Ownership is a
 *     business event, not a field edit.
 *
 * CROSS-AGGREGATE CONSISTENCY. The vehicle references its owner and branch by
 * id, never by object — the DDD rule that keeps aggregates independent. The
 * invariant "owner and vehicle share a branch" is enforced with data the caller
 * supplies (transferOwnership takes the new owner's branch and asserts it
 * matches), because the aggregate cannot load the Customer aggregate to check.
 *
 * DEACTIVATED, NEVER DELETED (ADR-018). Events are recorded, not dispatched; the
 * repository releases them after a successful write (ADR-010).
 */
final class Vehicle
{
    private const MIN_YEAR = 1900;
    private const MAX_YEAR = 2100;
    private const MAX_TEXT_LENGTH = 60;
    private const MAX_COLOR_LENGTH = 40;
    private const MAX_VIN_LENGTH = 17;
    private const MAX_NOTES_LENGTH = 5000;

    /**
     * @var list<EventInterface>
     */
    private array $recordedEvents = [];

    private function __construct(
        private ?VehicleId $id,
        private readonly BranchId $branchId,
        private CustomerId $customerId,
        private PlateNumber $plate,
        private VehicleType $type,
        private ?string $vin,
        private ?string $make,
        private ?string $model,
        private ?int $modelYear,
        private ?string $color,
        private VehicleStatus $status,
        private ?string $notes,
        private readonly DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
    ) {
    }

    // -----------------------------------------------------------------------
    // Construction
    // -----------------------------------------------------------------------

    /**
     * Registers a new vehicle for a customer at that customer's branch.
     *
     * The caller (an application service) supplies the branch, having loaded the
     * owning customer — the aggregate does not reach across to the Customer
     * aggregate. The duplicate-active-plate rule is enforced by the service
     * before this vehicle is saved, not here.
     *
     * @throws InvalidValueException
     */
    public static function register(
        BranchId $branchId,
        CustomerId $customerId,
        PlateNumber $plate,
        VehicleType $type,
        ?string $vin = null,
        ?string $make = null,
        ?string $model = null,
        ?int $modelYear = null,
        ?string $color = null,
        ?string $notes = null,
        ?DateTimeImmutable $now = null,
    ): self {
        $timestamp = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));

        $vehicle = new self(
            id: null,
            branchId: $branchId,
            customerId: $customerId,
            plate: $plate,
            type: $type,
            vin: self::normaliseVin($vin),
            make: self::normaliseText($make, self::MAX_TEXT_LENGTH),
            model: self::normaliseText($model, self::MAX_TEXT_LENGTH),
            modelYear: self::validateYear($modelYear),
            color: self::normaliseText($color, self::MAX_COLOR_LENGTH),
            status: VehicleStatus::Active,
            notes: self::normaliseNotes($notes),
            createdAt: $timestamp,
            updatedAt: $timestamp,
        );

        $vehicle->recordedEvents[] = new VehicleCreated(
            vehicleId: 0,
            branchId: $branchId->toInt(),
            customerId: $customerId->toInt(),
            type: $type->value,
        );

        return $vehicle;
    }

    /**
     * Rebuilds a vehicle from storage. Records no events.
     *
     * @internal Repository mapper only.
     */
    public static function reconstitute(
        VehicleId $id,
        BranchId $branchId,
        CustomerId $customerId,
        PlateNumber $plate,
        VehicleType $type,
        ?string $vin,
        ?string $make,
        ?string $model,
        ?int $modelYear,
        ?string $color,
        VehicleStatus $status,
        ?string $notes,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            branchId: $branchId,
            customerId: $customerId,
            plate: $plate,
            type: $type,
            vin: $vin,
            make: $make,
            model: $model,
            modelYear: $modelYear,
            color: $color,
            status: $status,
            notes: $notes,
            createdAt: self::toUtc($createdAt),
            updatedAt: self::toUtc($updatedAt),
        );
    }

    // -----------------------------------------------------------------------
    // Identity
    // -----------------------------------------------------------------------

    public function id(): ?VehicleId
    {
        return $this->id;
    }

    /**
     * @throws InvalidValueException When not yet persisted.
     */
    public function requireId(): VehicleId
    {
        if (null === $this->id) {
            throw InvalidValueException::because('Vehicle', 'has not been persisted yet and has no identifier');
        }

        return $this->id;
    }

    public function isPersisted(): bool
    {
        return null !== $this->id;
    }

    /**
     * @throws InvalidValueException When already assigned.
     *
     * @internal Repository only, immediately after INSERT.
     */
    public function assignId(VehicleId $id): void
    {
        if (null !== $this->id) {
            throw InvalidValueException::because('Vehicle', 'already has an identifier and cannot be reassigned');
        }

        $this->id = $id;

        foreach ($this->recordedEvents as $index => $event) {
            if ($event instanceof VehicleCreated) {
                $this->recordedEvents[$index] = new VehicleCreated(
                    vehicleId: $id->toInt(),
                    branchId: $event->branchId,
                    customerId: $event->customerId,
                    type: $event->type,
                );
            }
        }
    }

    // -----------------------------------------------------------------------
    // Accessors
    // -----------------------------------------------------------------------

    public function branchId(): BranchId
    {
        return $this->branchId;
    }

    public function customerId(): CustomerId
    {
        return $this->customerId;
    }

    public function plate(): PlateNumber
    {
        return $this->plate;
    }

    public function type(): VehicleType
    {
        return $this->type;
    }

    public function vin(): ?string
    {
        return $this->vin;
    }

    public function make(): ?string
    {
        return $this->make;
    }

    public function model(): ?string
    {
        return $this->model;
    }

    public function modelYear(): ?int
    {
        return $this->modelYear;
    }

    public function color(): ?string
    {
        return $this->color;
    }

    public function status(): VehicleStatus
    {
        return $this->status;
    }

    public function notes(): ?string
    {
        return $this->notes;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    // -----------------------------------------------------------------------
    // Behaviour
    // -----------------------------------------------------------------------

    public function activate(?DateTimeImmutable $now = null): void
    {
        if ($this->status->isActive()) {
            return;
        }

        $this->status = VehicleStatus::Active;
        $this->touch($now);

        $this->recordedEvents[] = new VehicleActivated(
            vehicleId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
        );
    }

    public function deactivate(?DateTimeImmutable $now = null): void
    {
        if (!$this->status->isActive()) {
            return;
        }

        $this->status = VehicleStatus::Inactive;
        $this->touch($now);

        $this->recordedEvents[] = new VehicleDeactivated(
            vehicleId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
        );
    }

    /**
     * Changes the registration plate.
     *
     * The duplicate-active-plate rule is checked by the application service
     * before this is called — the aggregate cannot see other vehicles.
     */
    public function changePlate(PlateNumber $plate, ?DateTimeImmutable $now = null): void
    {
        if ($this->plate->equals($plate)) {
            return;
        }

        $this->plate = $plate;
        $this->recordUpdate(['plate'], $now);
    }

    /**
     * Transfers the vehicle to a new owner within the same branch.
     *
     * The new owner's branch is passed in and asserted to match, so the aggregate
     * enforces the "owner and vehicle share a branch" invariant with data the
     * caller has already loaded. A cross-branch transfer is refused (v1 scope).
     *
     * @throws OwnershipTransferException When the new owner is at a different branch.
     */
    public function transferOwnership(
        CustomerId $newOwner,
        BranchId $newOwnerBranch,
        ?DateTimeImmutable $now = null,
    ): void {
        if (!$newOwnerBranch->equals($this->branchId)) {
            throw OwnershipTransferException::differentBranch($this->branchId, $newOwnerBranch);
        }

        if ($this->customerId->equals($newOwner)) {
            return;
        }

        $previousOwner    = $this->customerId;
        $this->customerId = $newOwner;
        $this->touch($now);

        // A distinct event, never coalesced into VehicleUpdated.
        $this->recordedEvents[] = new VehicleOwnershipTransferred(
            vehicleId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
            previousCustomerId: $previousOwner->toInt(),
            newCustomerId: $newOwner->toInt(),
        );
    }

    public function changeType(VehicleType $type, ?DateTimeImmutable $now = null): void
    {
        if ($this->type === $type) {
            return;
        }

        $this->type = $type;
        $this->recordUpdate(['type'], $now);
    }

    public function changeVin(?string $vin, ?DateTimeImmutable $now = null): void
    {
        $normalised = self::normaliseVin($vin);

        if ($normalised === $this->vin) {
            return;
        }

        $this->vin = $normalised;
        $this->recordUpdate(['vin'], $now);
    }

    /**
     * @throws InvalidValueException When the year is out of range.
     */
    public function changeSpecification(
        ?string $make,
        ?string $model,
        ?int $modelYear,
        ?string $color,
        ?DateTimeImmutable $now = null,
    ): void {
        $newMake  = self::normaliseText($make, self::MAX_TEXT_LENGTH);
        $newModel = self::normaliseText($model, self::MAX_TEXT_LENGTH);
        $newYear  = self::validateYear($modelYear);
        $newColor = self::normaliseText($color, self::MAX_COLOR_LENGTH);

        $changed = [];

        if ($newMake !== $this->make) {
            $this->make = $newMake;
            $changed[]  = 'make';
        }

        if ($newModel !== $this->model) {
            $this->model = $newModel;
            $changed[]   = 'model';
        }

        if ($newYear !== $this->modelYear) {
            $this->modelYear = $newYear;
            $changed[]       = 'model_year';
        }

        if ($newColor !== $this->color) {
            $this->color = $newColor;
            $changed[]   = 'color';
        }

        if ($changed !== []) {
            $this->recordUpdate($changed, $now);
        }
    }

    public function changeNotes(?string $notes, ?DateTimeImmutable $now = null): void
    {
        $normalised = self::normaliseNotes($notes);

        if ($normalised === $this->notes) {
            return;
        }

        $this->notes = $normalised;
        $this->recordUpdate(['notes'], $now);
    }

    // -----------------------------------------------------------------------
    // Events
    // -----------------------------------------------------------------------

    /**
     * @return list<EventInterface>
     */
    public function releaseEvents(): array
    {
        $events               = $this->recordedEvents;
        $this->recordedEvents = [];

        return $events;
    }

    public function hasRecordedEvents(): bool
    {
        return $this->recordedEvents !== [];
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * @param list<string> $fields
     */
    private function recordUpdate(array $fields, ?DateTimeImmutable $now): void
    {
        $this->touch($now);

        foreach ($this->recordedEvents as $index => $event) {
            if ($event instanceof VehicleUpdated) {
                $this->recordedEvents[$index] = new VehicleUpdated(
                    vehicleId: $this->id?->toInt() ?? 0,
                    branchId: $this->branchId->toInt(),
                    changedFields: array_values(array_unique([...$event->changedFields, ...$fields])),
                );

                return;
            }
        }

        $this->recordedEvents[] = new VehicleUpdated(
            vehicleId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
            changedFields: $fields,
        );
    }

    private function touch(?DateTimeImmutable $now): void
    {
        $this->updatedAt = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }

    /**
     * Light VIN normalisation. No value object yet (approved): uppercase, strip
     * whitespace, cap length. Deliberately does not enforce the 17-character
     * checksum rules — that is deferred to a future Vin value object.
     */
    private static function normaliseVin(?string $vin): ?string
    {
        if (null === $vin) {
            return null;
        }

        $value = strtoupper(preg_replace('/\s+/', '', trim($vin)) ?? '');

        if ('' === $value) {
            return null;
        }

        return mb_substr($value, 0, self::MAX_VIN_LENGTH);
    }

    private static function normaliseText(?string $value, int $maxLength): ?string
    {
        if (null === $value) {
            return null;
        }

        $trimmed = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        if ('' === $trimmed) {
            return null;
        }

        return mb_substr($trimmed, 0, $maxLength);
    }

    private static function normaliseNotes(?string $notes): ?string
    {
        if (null === $notes) {
            return null;
        }

        $trimmed = trim($notes);

        if ('' === $trimmed) {
            return null;
        }

        return mb_strlen($trimmed) > self::MAX_NOTES_LENGTH
            ? mb_substr($trimmed, 0, self::MAX_NOTES_LENGTH)
            : $trimmed;
    }

    /**
     * @throws InvalidValueException When the year is outside a sane range.
     */
    private static function validateYear(?int $year): ?int
    {
        if (null === $year) {
            return null;
        }

        if ($year < self::MIN_YEAR || $year > self::MAX_YEAR) {
            throw InvalidValueException::because(
                'Model year',
                sprintf('must be between %d and %d', self::MIN_YEAR, self::MAX_YEAR),
                (string) $year
            );
        }

        return $year;
    }

    private static function toUtc(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $moment->setTimezone(new DateTimeZone('UTC'));
    }
}
