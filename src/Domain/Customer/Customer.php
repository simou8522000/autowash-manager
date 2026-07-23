<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Customer;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\Event\CustomerActivated;
use AutoWashManager\Domain\Customer\Event\CustomerCreated;
use AutoWashManager\Domain\Customer\Event\CustomerDeactivated;
use AutoWashManager\Domain\Customer\Event\CustomerUpdated;
use AutoWashManager\Domain\Customer\Name\CustomerName;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PhoneNumber;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A real client of the car wash. Aggregate root.
 *
 * IDENTITY. A customer has two identities, and the distinction is deliberate.
 * The PHONE NUMBER is the business identity — how the front desk recognises a
 * returning customer, and what must be unique within a branch. The CustomerId is
 * the technical identity — a surrogate key that never changes, so that a
 * customer swapping their SIM does not cascade a new key through every vehicle
 * and booking they own. Business key for humans, surrogate key for the database.
 *
 * AGGREGATE BOUNDARY. A customer owns their name, contacts, status and
 * preferences. They do NOT own their vehicles: Vehicle is a separate aggregate
 * root that references this customer's id (approved design). A booking will
 * reference a vehicle directly, so nesting vehicles here would force the whole
 * customer graph to load for a single-vehicle operation.
 *
 * BRANCH IS IMMUTABLE. A customer belongs to exactly one branch, set at
 * creation and never changed. Moving a customer between branches would break the
 * (branch_id, phone) identity and is a data-migration concern, not an everyday
 * operation, so the model does not offer it.
 *
 * DEACTIVATED, NEVER DELETED (ADR-018). Legal erasure is a separate future
 * anonymisation service; deactivation is the everyday "remove from my list".
 *
 * Events are recorded, not dispatched. The repository releases them after a
 * successful write (ADR-010) — an entity cannot know whether its transaction
 * committed, so it must not announce it.
 */
final class Customer
{
    private const MAX_NOTES_LENGTH = 5000;
    private const MAX_LANGUAGE_LENGTH = 10;

    /**
     * @var list<EventInterface>
     */
    private array $recordedEvents = [];

    private function __construct(
        private ?CustomerId $id,
        private readonly BranchId $branchId,
        private CustomerName $name,
        private PhoneNumber $phone,
        private ?EmailAddress $email,
        private CustomerStatus $status,
        private ?string $notes,
        private bool $marketingConsent,
        private ?string $preferredLanguage,
        private readonly DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
    ) {
    }

    // -----------------------------------------------------------------------
    // Construction
    // -----------------------------------------------------------------------

    /**
     * Creates a new customer, not yet persisted.
     *
     * @throws InvalidValueException
     */
    public static function create(
        BranchId $branchId,
        CustomerName $name,
        PhoneNumber $phone,
        ?EmailAddress $email = null,
        ?string $notes = null,
        bool $marketingConsent = false,
        ?string $preferredLanguage = null,
        ?DateTimeImmutable $now = null,
    ): self {
        $timestamp = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));

        $customer = new self(
            id: null,
            branchId: $branchId,
            name: $name,
            phone: $phone,
            email: $email,
            status: CustomerStatus::Active,
            notes: self::normaliseNotes($notes),
            marketingConsent: $marketingConsent,
            preferredLanguage: self::normaliseLanguage($preferredLanguage),
            createdAt: $timestamp,
            updatedAt: $timestamp,
        );

        // Recorded with a placeholder id; the repository backfills it via
        // assignId() once the insert has produced the real key.
        $customer->recordedEvents[] = new CustomerCreated(
            customerId: 0,
            branchId: $branchId->toInt(),
            type: $name->type()->value,
        );

        return $customer;
    }

    /**
     * Rebuilds a customer from storage. Records no events.
     *
     * @internal Repository mapper only.
     */
    public static function reconstitute(
        CustomerId $id,
        BranchId $branchId,
        CustomerName $name,
        PhoneNumber $phone,
        ?EmailAddress $email,
        CustomerStatus $status,
        ?string $notes,
        bool $marketingConsent,
        ?string $preferredLanguage,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            branchId: $branchId,
            name: $name,
            phone: $phone,
            email: $email,
            status: $status,
            notes: $notes,
            marketingConsent: $marketingConsent,
            preferredLanguage: $preferredLanguage,
            createdAt: self::toUtc($createdAt),
            updatedAt: self::toUtc($updatedAt),
        );
    }

    // -----------------------------------------------------------------------
    // Identity
    // -----------------------------------------------------------------------

    public function id(): ?CustomerId
    {
        return $this->id;
    }

    /**
     * @throws InvalidValueException When not yet persisted.
     */
    public function requireId(): CustomerId
    {
        if (null === $this->id) {
            throw InvalidValueException::because('Customer', 'has not been persisted yet and has no identifier');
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
    public function assignId(CustomerId $id): void
    {
        if (null !== $this->id) {
            throw InvalidValueException::because('Customer', 'already has an identifier and cannot be reassigned');
        }

        $this->id = $id;

        // Backfill the creation event recorded before the id existed.
        foreach ($this->recordedEvents as $index => $event) {
            if ($event instanceof CustomerCreated) {
                $this->recordedEvents[$index] = new CustomerCreated(
                    customerId: $id->toInt(),
                    branchId: $event->branchId,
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

    public function name(): CustomerName
    {
        return $this->name;
    }

    public function type(): CustomerType
    {
        return $this->name->type();
    }

    public function phone(): PhoneNumber
    {
        return $this->phone;
    }

    public function email(): ?EmailAddress
    {
        return $this->email;
    }

    public function status(): CustomerStatus
    {
        return $this->status;
    }

    public function notes(): ?string
    {
        return $this->notes;
    }

    public function hasMarketingConsent(): bool
    {
        return $this->marketingConsent;
    }

    public function preferredLanguage(): ?string
    {
        return $this->preferredLanguage;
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

    public function canMakeBookings(): bool
    {
        return $this->status->canMakeBookings();
    }

    // -----------------------------------------------------------------------
    // Behaviour
    // -----------------------------------------------------------------------

    public function activate(?DateTimeImmutable $now = null): void
    {
        if ($this->status->isActive()) {
            return;
        }

        $this->status = CustomerStatus::Active;
        $this->touch($now);

        $this->recordedEvents[] = new CustomerActivated(
            customerId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
        );
    }

    public function deactivate(?DateTimeImmutable $now = null): void
    {
        if (!$this->status->isActive()) {
            return;
        }

        $this->status = CustomerStatus::Inactive;
        $this->touch($now);

        $this->recordedEvents[] = new CustomerDeactivated(
            customerId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
        );
    }

    /**
     * Changes the customer's name.
     *
     * The type may change with it — an individual who registers a company can
     * become a business customer — which is exactly why the name is a single
     * polymorphic value rather than a fixed set of columns.
     */
    public function changeName(CustomerName $name, ?DateTimeImmutable $now = null): void
    {
        if ($this->name->equals($name)) {
            return;
        }

        // Enums compare by identity, so this is a true type transition check.
        $typeChanged = $this->name->type() !== $name->type();
        $this->name  = $name;

        $this->recordUpdate($typeChanged ? ['name', 'type'] : ['name'], $now);
    }

    /**
     * Changes the phone number — the business identity.
     *
     * Permitted (people change SIMs), but the new number must remain unique
     * within the branch. That uniqueness is enforced by the repository against
     * the database, not here: the entity cannot see other customers.
     */
    public function changePhone(PhoneNumber $phone, ?DateTimeImmutable $now = null): void
    {
        if ($this->phone->equals($phone)) {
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

    public function changeNotes(?string $notes, ?DateTimeImmutable $now = null): void
    {
        $normalised = self::normaliseNotes($notes);

        if ($normalised === $this->notes) {
            return;
        }

        $this->notes = $normalised;
        $this->recordUpdate(['notes'], $now);
    }

    /**
     * Records the customer's marketing-consent decision.
     *
     * Consent is a legal fact with an audit trail, which is why every change
     * emits an event: a later listener will record when and how consent moved.
     */
    public function setMarketingConsent(bool $granted, ?DateTimeImmutable $now = null): void
    {
        if ($this->marketingConsent === $granted) {
            return;
        }

        $this->marketingConsent = $granted;
        $this->recordUpdate(['marketing_consent'], $now);
    }

    public function changePreferredLanguage(?string $language, ?DateTimeImmutable $now = null): void
    {
        $normalised = self::normaliseLanguage($language);

        if ($normalised === $this->preferredLanguage) {
            return;
        }

        $this->preferredLanguage = $normalised;
        $this->recordUpdate(['preferred_language'], $now);
    }

    // -----------------------------------------------------------------------
    // Events
    // -----------------------------------------------------------------------

    /**
     * Hands over recorded events and clears the buffer. Repository use only,
     * after a successful write.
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

        // Coalesce consecutive field changes into a single update event so a
        // multi-field save produces one notification, not one per field.
        foreach ($this->recordedEvents as $index => $event) {
            if ($event instanceof CustomerUpdated) {
                $this->recordedEvents[$index] = new CustomerUpdated(
                    customerId: $this->id?->toInt() ?? 0,
                    branchId: $this->branchId->toInt(),
                    changedFields: array_values(array_unique([...$event->changedFields, ...$fields])),
                );

                return;
            }
        }

        $this->recordedEvents[] = new CustomerUpdated(
            customerId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
            changedFields: $fields,
        );
    }

    private function touch(?DateTimeImmutable $now): void
    {
        $this->updatedAt = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));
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

        // Notes are free text; a length cap keeps a runaway paste from bloating
        // the row. Truncation is multibyte-safe.
        return mb_strlen($trimmed) > self::MAX_NOTES_LENGTH
            ? mb_substr($trimmed, 0, self::MAX_NOTES_LENGTH)
            : $trimmed;
    }

    /**
     * Normalises a language tag to a lowercase BCP-47-ish token, or null.
     *
     * Deliberately lax: this stores a preference, it does not police the world's
     * language tags. Format validation would reject legitimate regional tags and
     * gain nothing.
     */
    private static function normaliseLanguage(?string $language): ?string
    {
        if (null === $language) {
            return null;
        }

        $trimmed = strtolower(trim($language));

        if ('' === $trimmed) {
            return null;
        }

        return mb_substr($trimmed, 0, self::MAX_LANGUAGE_LENGTH);
    }

    private static function toUtc(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $moment->setTimezone(new DateTimeZone('UTC'));
    }
}
