<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\ServiceCatalog;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceActivated;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceCreated;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceDeactivated;
use AutoWashManager\Domain\ServiceCatalog\Event\ServicePriceChanged;
use AutoWashManager\Domain\ServiceCatalog\Event\ServiceUpdated;
use AutoWashManager\Domain\Shared\Aggregate\AggregateRoot;
use AutoWashManager\Domain\Shared\Aggregate\HasTimestamps;
use AutoWashManager\Domain\Shared\Aggregate\RecordsDomainEvents;
use AutoWashManager\Domain\Shared\ComparableName;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A service a branch offers: an exterior wash, a wax, a ceramic coat.
 * Aggregate root.
 *
 * IDENTITY. ServiceId is the only identity. The name is a business label — it is
 * editable, and it may be reused once an old service has been retired — so it
 * could never be the key. Because the id is stable, renaming a service or
 * repricing it never orphans the booking lines that reference it.
 *
 * SOURCE OF SNAPSHOTS, NOT OF TRUTH FOR PAST BOOKINGS. A booking line copies this
 * service's name, price and duration at the moment the booking is made. Editing
 * the service afterwards changes what FUTURE bookings will cost and nothing else.
 * That is the whole point of the snapshot, and it is why this aggregate can be
 * edited freely without a guard protecting historical revenue.
 *
 * BRANCH IS IMMUTABLE. A service belongs to one branch for life; there is no
 * method to move it. A service offered at another branch is a different service,
 * priced by that branch in that branch's currency.
 *
 * CURRENCY NEVER CHANGES INDEPENDENTLY. There is deliberately no
 * changeCurrency(). A service's currency is its branch's, fixed at creation, and
 * changePrice() refuses an amount in any other currency. The only legitimate way
 * it could move is if the branch's did, and that path is already guarded
 * (CurrencyChangeGuardInterface). A second guard here would duplicate the seam
 * without adding protection.
 *
 * NO STATE MACHINE. activate() and deactivate() are an idempotent toggle, not an
 * ordered workflow — which is why, unlike Booking, this module has no transition
 * table and no transition exception. Retired means Inactive; there is no delete
 * (ADR-018).
 *
 * Events are recorded, not dispatched; the repository releases them only after a
 * successful commit (ADR-010).
 */
final class Service implements AggregateRoot
{
    use RecordsDomainEvents;
    use HasTimestamps;

    private const MAX_NAME_LENGTH = 150;
    private const MAX_DESCRIPTION_LENGTH = 5000;

    private function __construct(
        private ?ServiceId $id,
        private readonly BranchId $branchId,
        private string $name,
        private ?string $description,
        private Money $price,
        private int $durationMinutes,
        private ServiceStatus $status,
        private bool $isPublic,
        private int $displayOrder,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ) {
        $this->createdAt = $createdAt;
        $this->updatedAt = $updatedAt;
    }

    // -----------------------------------------------------------------------
    // Construction
    // -----------------------------------------------------------------------

    /**
     * Adds a service to a branch's catalogue. Records ServiceCreated.
     *
     * The price carries its own currency; that the currency matches the branch's
     * is a cross-aggregate rule the application layer checks, since the aggregate
     * cannot load the Branch.
     *
     * @throws InvalidValueException When the name is empty, the price is
     *                               negative, the duration is under a minute, or
     *                               the display order is negative.
     */
    public static function create(
        BranchId $branchId,
        string $name,
        Money $price,
        int $durationMinutes,
        ?string $description = null,
        bool $isPublic = true,
        int $displayOrder = 0,
        ?DateTimeImmutable $now = null,
    ): self {
        $timestamp = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));

        $service = new self(
            id: null,
            branchId: $branchId,
            name: self::normaliseName($name),
            description: self::normaliseDescription($description),
            price: self::validatePrice($price),
            durationMinutes: self::validateDuration($durationMinutes),
            status: ServiceStatus::Active,
            isPublic: $isPublic,
            displayOrder: self::validateDisplayOrder($displayOrder),
            createdAt: $timestamp,
            updatedAt: $timestamp,
        );

        $service->recordThat(new ServiceCreated(
            serviceId: 0,
            branchId: $branchId->toInt(),
        ));

        return $service;
    }

    /**
     * Rebuilds a service from storage. Records no events.
     *
     * @internal Repository mapper only.
     *
     * @throws InvalidValueException
     */
    public static function reconstitute(
        ServiceId $id,
        BranchId $branchId,
        string $name,
        ?string $description,
        Money $price,
        int $durationMinutes,
        ServiceStatus $status,
        bool $isPublic,
        int $displayOrder,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            branchId: $branchId,
            name: $name,
            description: $description,
            price: $price,
            durationMinutes: $durationMinutes,
            status: $status,
            isPublic: $isPublic,
            displayOrder: $displayOrder,
            createdAt: self::toUtc($createdAt),
            updatedAt: self::toUtc($updatedAt),
        );
    }

    // -----------------------------------------------------------------------
    // Identity
    // -----------------------------------------------------------------------

    public function id(): ?ServiceId
    {
        return $this->id;
    }

    /**
     * @throws InvalidValueException When not yet persisted.
     */
    public function requireId(): ServiceId
    {
        if (null === $this->id) {
            throw InvalidValueException::because('Service', 'has not been persisted yet and has no identifier');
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
    public function assignId(ServiceId $id): void
    {
        if (null !== $this->id) {
            throw InvalidValueException::because('Service', 'already has an identifier and cannot be reassigned');
        }

        $this->id = $id;

        // Every buffered event, not only the creation one: an aggregate mutated
        // before its first save has recorded those events with a placeholder id
        // too. The rule lives in AggregateIdBackfill so it holds identically for
        // every aggregate.
        $this->backfillAggregateId($id->toInt());
    }

    // -----------------------------------------------------------------------
    // Accessors
    // -----------------------------------------------------------------------

    public function branchId(): BranchId
    {
        return $this->branchId;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * The form the duplicate-name rule matches on.
     *
     * Derived rather than stored, so it can never drift from the name it
     * describes. The repository persists it into an indexed column purely so the
     * check does not scan the branch's catalogue on a write path.
     */
    public function comparableName(): string
    {
        return ComparableName::from($this->name)->value();
    }

    public function description(): ?string
    {
        return $this->description;
    }

    public function price(): Money
    {
        return $this->price;
    }

    public function currency(): Currency
    {
        return $this->price->currency;
    }

    public function durationMinutes(): int
    {
        return $this->durationMinutes;
    }

    public function status(): ServiceStatus
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    /**
     * Whether the service may be shown on a customer-facing surface.
     *
     * Orthogonal to status: an internal service is active and bookable by staff
     * while never appearing on a public form.
     */
    public function isPublic(): bool
    {
        return $this->isPublic;
    }

    public function displayOrder(): int
    {
        return $this->displayOrder;
    }

    // -----------------------------------------------------------------------
    // Behaviour
    // -----------------------------------------------------------------------

    /**
     * @throws InvalidValueException When the name is empty.
     */
    public function rename(string $name, ?DateTimeImmutable $now = null): void
    {
        $normalised = self::normaliseName($name);

        if ($normalised === $this->name) {
            return;
        }

        $this->name = $normalised;
        $this->recordUpdate(['name'], $now);
    }

    public function changeDescription(?string $description, ?DateTimeImmutable $now = null): void
    {
        $normalised = self::normaliseDescription($description);

        if ($normalised === $this->description) {
            return;
        }

        $this->description = $normalised;
        $this->recordUpdate(['description'], $now);
    }

    /**
     * Reprices the service.
     *
     * Records ServicePriceChanged rather than a generic update, and refuses any
     * amount in another currency — repricing is not a route to changing the
     * currency.
     *
     * @throws InvalidValueException When the currency differs or the price is negative.
     */
    public function changePrice(Money $price, ?DateTimeImmutable $now = null): void
    {
        if (!$price->currency->equals($this->price->currency)) {
            throw InvalidValueException::currencyMismatch(
                $this->price->currency->code,
                $price->currency->code
            );
        }

        self::validatePrice($price);

        if ($price->equals($this->price)) {
            return;
        }

        $previous     = $this->price;
        $this->price  = $price;
        $this->touch($now);

        $this->recordThat(new ServicePriceChanged(
            serviceId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
            previousMinorUnits: $previous->minorUnits,
            newMinorUnits: $price->minorUnits,
            currency: $price->currency->code,
        ));
    }

    /**
     * @throws InvalidValueException When the duration is under a minute.
     */
    public function changeDuration(int $durationMinutes, ?DateTimeImmutable $now = null): void
    {
        $validated = self::validateDuration($durationMinutes);

        if ($validated === $this->durationMinutes) {
            return;
        }

        $this->durationMinutes = $validated;
        $this->recordUpdate(['duration_minutes'], $now);
    }

    public function changeVisibility(bool $isPublic, ?DateTimeImmutable $now = null): void
    {
        if ($isPublic === $this->isPublic) {
            return;
        }

        $this->isPublic = $isPublic;
        $this->recordUpdate(['is_public'], $now);
    }

    /**
     * @throws InvalidValueException When the order is negative.
     */
    public function changeDisplayOrder(int $displayOrder, ?DateTimeImmutable $now = null): void
    {
        $validated = self::validateDisplayOrder($displayOrder);

        if ($validated === $this->displayOrder) {
            return;
        }

        $this->displayOrder = $validated;
        $this->recordUpdate(['display_order'], $now);
    }

    /**
     * Returns the service to the bookable catalogue. Idempotent.
     */
    public function activate(?DateTimeImmutable $now = null): void
    {
        if ($this->status->isActive()) {
            return;
        }

        $this->status = ServiceStatus::Active;
        $this->touch($now);

        $this->recordThat(new ServiceActivated(
            serviceId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
        ));
    }

    /**
     * Retires the service. Idempotent. This is the only removal there is.
     */
    public function deactivate(?DateTimeImmutable $now = null): void
    {
        if (!$this->status->isActive()) {
            return;
        }

        $this->status = ServiceStatus::Inactive;
        $this->touch($now);

        $this->recordThat(new ServiceDeactivated(
            serviceId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
        ));
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Records a field change, coalescing consecutive changes into a single
     * update event. Event construction stays here; the buffer plumbing comes
     * from RecordsDomainEvents.
     *
     * @param list<string> $fields
     */
    private function recordUpdate(array $fields, ?DateTimeImmutable $now): void
    {
        $this->touch($now);

        $serviceId = $this->id?->toInt() ?? 0;
        $branchId  = $this->branchId->toInt();

        $merged = false;
        $this->mapRecordedEvents(
            static function (EventInterface $event) use (&$merged, $fields, $serviceId, $branchId): EventInterface {
                if ($merged || !$event instanceof ServiceUpdated) {
                    return $event;
                }

                $merged = true;

                return new ServiceUpdated(
                    serviceId: $serviceId,
                    branchId: $branchId,
                    changedFields: array_values(array_unique([...$event->changedFields, ...$fields])),
                );
            }
        );

        if (!$merged) {
            $this->recordThat(new ServiceUpdated(
                serviceId: $serviceId,
                branchId: $branchId,
                changedFields: $fields,
            ));
        }
    }

    /**
     * @throws InvalidValueException
     */
    private static function normaliseName(string $name): string
    {
        $trimmed = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        if ('' === $trimmed) {
            throw InvalidValueException::because('Service name', 'must not be empty');
        }

        return mb_substr($trimmed, 0, self::MAX_NAME_LENGTH);
    }

    private static function normaliseDescription(?string $description): ?string
    {
        if (null === $description) {
            return null;
        }

        $trimmed = trim($description);

        if ('' === $trimmed) {
            return null;
        }

        return mb_strlen($trimmed) > self::MAX_DESCRIPTION_LENGTH
            ? mb_substr($trimmed, 0, self::MAX_DESCRIPTION_LENGTH)
            : $trimmed;
    }

    /**
     * Zero is allowed — a complimentary or promotional service is legitimate.
     *
     * @throws InvalidValueException When negative.
     */
    private static function validatePrice(Money $price): Money
    {
        if ($price->isNegative()) {
            throw InvalidValueException::because(
                'Service price',
                'must not be negative',
                $price->toDecimalString()
            );
        }

        return $price;
    }

    /**
     * A service must consume time: a zero-duration service would produce an
     * empty booking window, which DateRange refuses to construct.
     *
     * @throws InvalidValueException
     */
    private static function validateDuration(int $durationMinutes): int
    {
        if ($durationMinutes < 1) {
            throw InvalidValueException::because(
                'Service duration',
                'must be at least one minute',
                (string) $durationMinutes
            );
        }

        return $durationMinutes;
    }

    /**
     * @throws InvalidValueException
     */
    private static function validateDisplayOrder(int $displayOrder): int
    {
        if ($displayOrder < 0) {
            throw InvalidValueException::because(
                'Service display order',
                'must not be negative',
                (string) $displayOrder
            );
        }

        return $displayOrder;
    }
}
