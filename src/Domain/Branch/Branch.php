<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch;

use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Branch\Event\BranchActivated;
use AutoWashManager\Domain\Branch\Event\BranchCreated;
use AutoWashManager\Domain\Branch\Event\BranchDeactivated;
use AutoWashManager\Domain\Branch\Event\BranchUpdated;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Shared\Timezone;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A physical car wash location. Aggregate root.
 *
 * WHAT A BRANCH IS: a place where cars are washed. It owns its own schedule,
 * timezone and currency, and every customer, vehicle and booking in the system
 * belongs to exactly one.
 *
 * WHAT IT IS NOT: a tenant, a franchise, or a WordPress site. Those are
 * permission and reporting concerns layered above; conflating them here would
 * make a second location require a second WordPress install.
 *
 * AGGREGATE BOUNDARY. WeeklySchedule, Timezone and Currency are owned by the
 * branch and modified only through it. Nothing outside reaches in to change a
 * branch's opening hours; it asks the branch to change them, so the invariants
 * are checked in one place.
 *
 * MUTABLE BY DESIGN. Unlike the value objects, this is an entity: it has
 * identity that persists across changes. A branch that changes its name is
 * still the same branch. Mutation is confined to intention-revealing methods
 * (rename, changeSchedule, deactivate) rather than setters, so every change has
 * a name and an invariant attached to it.
 *
 * EVENTS ARE RECORDED, NOT DISPATCHED. The entity appends to an internal list;
 * the repository pulls them after a successful write and hands them to the
 * dispatcher. This is what keeps ADR-010's post-commit guarantee true — an
 * entity has no way to know whether its transaction committed, so it must not
 * be the thing that announces it.
 */
final class Branch
{
    private const MAX_NAME_LENGTH = 150;

    /**
     * Events recorded since the last release, awaiting a successful commit.
     *
     * @var list<EventInterface>
     */
    private array $recordedEvents = [];

    /**
     * @param list<string> $addressLines
     */
    private function __construct(
        private ?BranchId $id,
        private readonly Slug $slug,
        private string $name,
        private BranchStatus $status,
        private Timezone $timezone,
        private Currency $currency,
        private WeeklySchedule $schedule,
        private ?PhoneNumber $phone,
        private ?EmailAddress $email,
        private array $addressLines,
        private ?string $city,
        private ?string $countryCode,
        private readonly bool $isDefault,
        private readonly DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
    ) {
    }

    // -----------------------------------------------------------------------
    // Construction
    // -----------------------------------------------------------------------

    /**
     * Creates a new branch, not yet persisted.
     *
     * The schedule starts CLOSED. An operator must state their opening hours
     * deliberately — defaulting to "09:00–17:00 every day" would let a branch
     * accept bookings for times nobody is staffed to work.
     *
     * @throws InvalidValueException
     */
    public static function create(
        Slug $slug,
        string $name,
        Timezone $timezone,
        Currency $currency,
        bool $isDefault = false,
        ?DateTimeImmutable $now = null,
    ): self {
        $timestamp = self::normaliseToUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));

        $branch = new self(
            id: null,
            slug: $slug,
            name: self::validateName($name),
            status: BranchStatus::Active,
            timezone: $timezone,
            currency: $currency,
            schedule: WeeklySchedule::closed(),
            phone: null,
            email: null,
            addressLines: [],
            city: null,
            countryCode: null,
            isDefault: $isDefault,
            createdAt: $timestamp,
            updatedAt: $timestamp,
        );

        // Recorded now; the identifier is filled in by the repository once the
        // insert has produced one, immediately before the events are released.
        $branch->recordedEvents[] = new BranchCreated(
            branchId: 0,
            slug: $slug->value,
            name: $branch->name,
            currency: $currency->code,
            timezone: $timezone->identifier,
            isDefault: $isDefault,
        );

        return $branch;
    }

    /**
     * Rebuilds a branch from storage.
     *
     * Records no events: reconstitution is not a business occurrence. This is
     * the only way Infrastructure may create a Branch with an identity.
     *
     * @param list<string> $addressLines
     *
     * @internal Called by the repository mapper only.
     */
    public static function reconstitute(
        BranchId $id,
        Slug $slug,
        string $name,
        BranchStatus $status,
        Timezone $timezone,
        Currency $currency,
        WeeklySchedule $schedule,
        ?PhoneNumber $phone,
        ?EmailAddress $email,
        array $addressLines,
        ?string $city,
        ?string $countryCode,
        bool $isDefault,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            slug: $slug,
            name: $name,
            status: $status,
            timezone: $timezone,
            currency: $currency,
            schedule: $schedule,
            phone: $phone,
            email: $email,
            addressLines: $addressLines,
            city: $city,
            countryCode: $countryCode,
            isDefault: $isDefault,
            createdAt: self::normaliseToUtc($createdAt),
            updatedAt: self::normaliseToUtc($updatedAt),
        );
    }

    // -----------------------------------------------------------------------
    // Identity
    // -----------------------------------------------------------------------

    public function id(): ?BranchId
    {
        return $this->id;
    }

    /**
     * The identifier, for code that has already established the branch is saved.
     *
     * @throws InvalidValueException When the branch has not been persisted.
     */
    public function requireId(): BranchId
    {
        if (null === $this->id) {
            throw InvalidValueException::because(
                'Branch',
                'has not been persisted yet and has no identifier'
            );
        }

        return $this->id;
    }

    public function isPersisted(): bool
    {
        return null !== $this->id;
    }

    /**
     * Assigns the identifier produced by the insert.
     *
     * @throws InvalidValueException When the branch already has an identifier.
     *
     * @internal Called by the repository immediately after INSERT.
     */
    public function assignId(BranchId $id): void
    {
        if (null !== $this->id) {
            throw InvalidValueException::because(
                'Branch',
                'already has an identifier and cannot be reassigned'
            );
        }

        $this->id = $id;

        // Backfill the creation event, which was recorded before the identifier
        // existed. Rewriting it here keeps listeners from receiving a zero.
        foreach ($this->recordedEvents as $index => $event) {
            if ($event instanceof BranchCreated) {
                $this->recordedEvents[$index] = new BranchCreated(
                    branchId: $id->toInt(),
                    slug: $event->slug,
                    name: $event->name,
                    currency: $event->currency,
                    timezone: $event->timezone,
                    isDefault: $event->isDefault,
                );
            }
        }
    }

    // -----------------------------------------------------------------------
    // Accessors
    // -----------------------------------------------------------------------

    public function slug(): Slug
    {
        return $this->slug;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function status(): BranchStatus
    {
        return $this->status;
    }

    public function timezone(): Timezone
    {
        return $this->timezone;
    }

    public function currency(): Currency
    {
        return $this->currency;
    }

    public function schedule(): WeeklySchedule
    {
        return $this->schedule;
    }

    public function phone(): ?PhoneNumber
    {
        return $this->phone;
    }

    public function email(): ?EmailAddress
    {
        return $this->email;
    }

    /**
     * @return list<string>
     */
    public function addressLines(): array
    {
        return $this->addressLines;
    }

    public function city(): ?string
    {
        return $this->city;
    }

    public function countryCode(): ?string
    {
        return $this->countryCode;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    // -----------------------------------------------------------------------
    // Behaviour
    // -----------------------------------------------------------------------

    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    public function acceptsBookings(): bool
    {
        return $this->status->acceptsBookings();
    }

    /**
     * Whether the branch is open at a given UTC instant.
     *
     * A deactivated branch is never open, regardless of its schedule. Checking
     * status here rather than leaving it to callers means no booking path can
     * forget.
     */
    public function isOpenAt(DateTimeImmutable $instant): bool
    {
        if (!$this->status->acceptsBookings()) {
            return false;
        }

        return $this->schedule->isOpenAt($instant, $this->timezone);
    }

    /**
     * Begins trading. Idempotent — no event if already active.
     */
    public function activate(?DateTimeImmutable $now = null): void
    {
        if ($this->status->isActive()) {
            return;
        }

        $this->status = BranchStatus::Active;
        $this->touch($now);

        $this->recordedEvents[] = new BranchActivated(
            branchId: $this->id?->toInt() ?? 0,
            slug: $this->slug->value,
        );
    }

    /**
     * Stops trading. Idempotent — no event if already inactive.
     *
     * The default branch cannot be deactivated. Every customer, vehicle and
     * booking carries a branch, so an installation with no active branch can
     * neither take a booking nor show a sensible screen — and a single-location
     * operator who deactivated their only branch would have no obvious route
     * back, because the branch UI is hidden until a second one exists (ADR-008).
     *
     * @throws InvalidValueException When this is the default branch.
     */
    public function deactivate(?DateTimeImmutable $now = null): void
    {
        if ($this->isDefault) {
            throw InvalidValueException::because(
                'Branch',
                'the default branch cannot be deactivated. Designate another branch as '
                . 'default first, or the installation would be left with nowhere to take bookings'
            );
        }

        if (!$this->status->isActive()) {
            return;
        }

        $this->status = BranchStatus::Inactive;
        $this->touch($now);

        $this->recordedEvents[] = new BranchDeactivated(
            branchId: $this->id?->toInt() ?? 0,
            slug: $this->slug->value,
        );
    }

    /**
     * Changes the display name. The slug is deliberately NOT regenerated.
     *
     * @throws InvalidValueException
     */
    public function rename(string $name, ?DateTimeImmutable $now = null): void
    {
        $validated = self::validateName($name);

        if ($validated === $this->name) {
            return;
        }

        $this->name = $validated;
        $this->recordUpdate(['name'], $now);
    }

    public function changeSchedule(WeeklySchedule $schedule, ?DateTimeImmutable $now = null): void
    {
        if ($this->schedule->equals($schedule)) {
            return;
        }

        $this->schedule = $schedule;
        $this->recordUpdate(['schedule'], $now);
    }

    public function changeTimezone(Timezone $timezone, ?DateTimeImmutable $now = null): void
    {
        if ($this->timezone->equals($timezone)) {
            return;
        }

        $this->timezone = $timezone;
        $this->recordUpdate(['timezone'], $now);
    }

    /**
     * Changes the trading currency, if no money has moved through this branch.
     *
     * Guarded because stored amounts are bare integers in minor units. Switching
     * SAR to USD on a branch with history would silently reinterpret every one
     * of them — a 15000 that meant 150.00 SAR would start reading as $150.00.
     * Nothing errors; the revenue reports simply become fiction.
     *
     * @throws InvalidValueException When financial records exist.
     */
    public function changeCurrency(
        Currency $currency,
        CurrencyChangeGuardInterface $guard,
        ?DateTimeImmutable $now = null,
    ): void {
        if ($this->currency->equals($currency)) {
            return;
        }

        if (null !== $this->id && !$guard->allowsCurrencyChange($this->id)) {
            throw InvalidValueException::because(
                'Branch currency',
                sprintf(
                    'cannot be changed from %s to %s because this branch already has financial '
                    . 'records. Stored amounts are minor units with no currency of their own, so '
                    . 'changing it would silently reinterpret every historical total',
                    $this->currency->code,
                    $currency->code
                )
            );
        }

        $this->currency = $currency;
        $this->recordUpdate(['currency'], $now);
    }

    public function changePhone(?PhoneNumber $phone, ?DateTimeImmutable $now = null): void
    {
        if ($this->phone?->e164 === $phone?->e164) {
            return;
        }

        $this->phone = $phone;
        $this->recordUpdate(['phone'], $now);
    }

    public function changeEmail(?EmailAddress $email, ?DateTimeImmutable $now = null): void
    {
        if ($this->email?->value === $email?->value) {
            return;
        }

        $this->email = $email;
        $this->recordUpdate(['email'], $now);
    }

    /**
     * @param list<string> $addressLines
     */
    public function changeAddress(
        array $addressLines,
        ?string $city,
        ?string $countryCode,
        ?DateTimeImmutable $now = null,
    ): void {
        $trimmed = array_map('trim', $addressLines);
        $lines   = array_values(array_filter($trimmed, static fn (string $l): bool => '' !== $l));
        $country = null === $countryCode ? null : strtoupper(trim($countryCode));

        if ($lines === $this->addressLines && $city === $this->city && $country === $this->countryCode) {
            return;
        }

        $this->addressLines = $lines;
        $this->city         = $city;
        $this->countryCode  = $country;

        $this->recordUpdate(['address'], $now);
    }

    // -----------------------------------------------------------------------
    // Events
    // -----------------------------------------------------------------------

    /**
     * Hands over recorded events and clears the buffer.
     *
     * Called by the repository AFTER a successful write. Clearing on release
     * ensures an event cannot be dispatched twice if the entity is saved again.
     *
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

        // Merge into a pending update event rather than emitting one per field,
        // so a multi-field save produces a single notification.
        foreach ($this->recordedEvents as $index => $event) {
            if ($event instanceof BranchUpdated) {
                $this->recordedEvents[$index] = new BranchUpdated(
                    branchId: $this->id?->toInt() ?? 0,
                    slug: $this->slug->value,
                    changedFields: array_values(array_unique([...$event->changedFields, ...$fields])),
                );

                return;
            }
        }

        $this->recordedEvents[] = new BranchUpdated(
            branchId: $this->id?->toInt() ?? 0,
            slug: $this->slug->value,
            changedFields: $fields,
        );
    }

    private function touch(?DateTimeImmutable $now): void
    {
        $this->updatedAt = self::normaliseToUtc(
            $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'))
        );
    }

    /**
     * @throws InvalidValueException
     */
    private static function validateName(string $name): string
    {
        $trimmed = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        if ('' === $trimmed) {
            throw InvalidValueException::because('Branch name', 'must not be empty');
        }

        if (mb_strlen($trimmed) > self::MAX_NAME_LENGTH) {
            throw InvalidValueException::because(
                'Branch name',
                sprintf('must not exceed %d characters', self::MAX_NAME_LENGTH)
            );
        }

        return $trimmed;
    }

    /**
     * All timestamps are UTC (ARCHITECTURE.md §10.5). Input in another zone is
     * converted rather than rejected, so a caller cannot accidentally store a
     * local time.
     */
    private static function normaliseToUtc(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $moment->setTimezone(new DateTimeZone('UTC'));
    }
}
