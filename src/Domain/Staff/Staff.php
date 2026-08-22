<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Staff;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Aggregate\AggregateRoot;
use AutoWashManager\Domain\Shared\Aggregate\HasTimestamps;
use AutoWashManager\Domain\Shared\Aggregate\RecordsDomainEvents;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Staff\Event\StaffActivated;
use AutoWashManager\Domain\Staff\Event\StaffCreated;
use AutoWashManager\Domain\Staff\Event\StaffDeactivated;
use AutoWashManager\Domain\Staff\Event\StaffUpdated;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A person who works at a branch. Aggregate root.
 *
 * DELIBERATELY THE SMALLEST AGGREGATE IN THE PROJECT. It answers one question —
 * who is on this branch's roster — and nothing else. Shifts, working hours,
 * leave, skills, permissions, payroll, WordPress user accounts and booking
 * assignment are all real needs and all belong to later modules. Every one of
 * them would be easy to add here now and expensive to unpick later, because each
 * drags its own lifecycle into an aggregate whose lifecycle is a single flag.
 *
 * IDENTITY. StaffId is the only identity. A person's name is not identity: two
 * employees may legitimately share one, and people change their names. Because
 * the id is stable, a rename never orphans whatever future modules come to
 * reference this person.
 *
 * BRANCH IS IMMUTABLE. Someone works at one branch for the life of this record;
 * there is no method to move them. A transfer is a decision with consequences
 * (their history stays with the old branch) that a field edit would silently
 * bury — so it is left absent until a module actually needs it.
 *
 * NO NAME UNIQUENESS. Unlike Service, there is deliberately no "no two active
 * staff share a name" rule and no repository method to support one. Two people
 * named John Smith is ordinary, and a system that refused the second would be
 * wrong about the world.
 *
 * NO STATE MACHINE. activate() and deactivate() are an idempotent toggle with no
 * ordered progression, so unlike Booking there is no transition table and no
 * transition exception. A leaver is deactivated, never deleted (ADR-018).
 *
 * The phone is the shared PhoneNumber value object — the same validated type
 * Customer uses — rather than a bare string. It is nullable because a branch may
 * genuinely not hold a number for someone.
 *
 * Events are recorded, not dispatched; the repository releases them only after a
 * successful commit (ADR-010).
 */
final class Staff implements AggregateRoot
{
    use RecordsDomainEvents;
    use HasTimestamps;

    private const MAX_NAME_LENGTH = 150;
    private const MAX_ROLE_LENGTH = 60;
    private const MAX_COMMISSION  = 100;

    private function __construct(
        private ?StaffId $id,
        private readonly BranchId $branchId,
        private string $fullName,
        private ?PhoneNumber $phone,
        private StaffStatus $status,
        private int $displayOrder,
        private ?string $role,
        private int $commissionPct,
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
     * Adds a person to a branch's roster. Records StaffCreated.
     *
     * @throws InvalidValueException When the name is empty or the display order
     *                               is negative.
     */
    public static function create(
        BranchId $branchId,
        string $fullName,
        ?PhoneNumber $phone = null,
        int $displayOrder = 0,
        ?string $role = null,
        int $commissionPct = 0,
        ?DateTimeImmutable $now = null,
    ): self {
        $timestamp = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));

        $staff = new self(
            id: null,
            branchId: $branchId,
            fullName: self::normaliseName($fullName),
            phone: $phone,
            status: StaffStatus::Active,
            displayOrder: self::validateDisplayOrder($displayOrder),
            role: self::normaliseRole($role),
            commissionPct: self::validateCommission($commissionPct),
            createdAt: $timestamp,
            updatedAt: $timestamp,
        );

        $staff->recordThat(new StaffCreated(
            staffId: 0,
            branchId: $branchId->toInt(),
        ));

        return $staff;
    }

    /**
     * Rebuilds a staff member from storage. Records no events.
     *
     * @internal Repository mapper only.
     */
    public static function reconstitute(
        StaffId $id,
        BranchId $branchId,
        string $fullName,
        ?PhoneNumber $phone,
        StaffStatus $status,
        int $displayOrder,
        ?string $role,
        int $commissionPct,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            branchId: $branchId,
            fullName: $fullName,
            phone: $phone,
            status: $status,
            displayOrder: $displayOrder,
            role: $role,
            commissionPct: max(0, min(self::MAX_COMMISSION, $commissionPct)),
            createdAt: self::toUtc($createdAt),
            updatedAt: self::toUtc($updatedAt),
        );
    }

    // -----------------------------------------------------------------------
    // Identity
    // -----------------------------------------------------------------------

    public function id(): ?StaffId
    {
        return $this->id;
    }

    /**
     * @throws InvalidValueException When not yet persisted.
     */
    public function requireId(): StaffId
    {
        if (null === $this->id) {
            throw InvalidValueException::because('Staff', 'has not been persisted yet and has no identifier');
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
    public function assignId(StaffId $id): void
    {
        if (null !== $this->id) {
            throw InvalidValueException::because('Staff', 'already has an identifier and cannot be reassigned');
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

    public function fullName(): string
    {
        return $this->fullName;
    }

    public function phone(): ?PhoneNumber
    {
        return $this->phone;
    }

    public function hasPhone(): bool
    {
        return null !== $this->phone;
    }

    public function status(): StaffStatus
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    public function displayOrder(): int
    {
        return $this->displayOrder;
    }

    /**
     * The person's job title (Washer, Detailer, Manager…), or null when none was
     * recorded. Free text rather than an enum: a branch's role names are its own,
     * and the roster does not act on the value.
     */
    public function role(): ?string
    {
        return $this->role;
    }

    /**
     * The commission rate as a whole percentage, 0..100. Zero when none was set.
     */
    public function commissionPct(): int
    {
        return $this->commissionPct;
    }

    // -----------------------------------------------------------------------
    // Behaviour
    // -----------------------------------------------------------------------

    /**
     * @throws InvalidValueException When the name is empty.
     */
    public function rename(string $fullName, ?DateTimeImmutable $now = null): void
    {
        $normalised = self::normaliseName($fullName);

        if ($normalised === $this->fullName) {
            return;
        }

        $this->fullName = $normalised;
        $this->recordUpdate(['full_name'], $now);
    }

    /**
     * Sets or clears the contact number.
     */
    public function changePhone(?PhoneNumber $phone, ?DateTimeImmutable $now = null): void
    {
        if ($this->phoneMatches($phone)) {
            return;
        }

        $this->phone = $phone;
        $this->recordUpdate(['phone'], $now);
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
     * Returns the person to the roster. Idempotent.
     */
    public function activate(?DateTimeImmutable $now = null): void
    {
        if ($this->status->isActive()) {
            return;
        }

        $this->status = StaffStatus::Active;
        $this->touch($now);

        $this->recordThat(new StaffActivated(
            staffId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
        ));
    }

    /**
     * Takes the person off the roster. Idempotent. This is the only removal
     * there is.
     */
    public function deactivate(?DateTimeImmutable $now = null): void
    {
        if (!$this->status->isActive()) {
            return;
        }

        $this->status = StaffStatus::Inactive;
        $this->touch($now);

        $this->recordThat(new StaffDeactivated(
            staffId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
        ));
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Compares the incoming phone with the held one, treating null as a value.
     */
    private function phoneMatches(?PhoneNumber $phone): bool
    {
        if (null === $phone || null === $this->phone) {
            return null === $phone && null === $this->phone;
        }

        return $this->phone->equals($phone);
    }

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

        $staffId  = $this->id?->toInt() ?? 0;
        $branchId = $this->branchId->toInt();

        $merged = false;
        $this->mapRecordedEvents(
            static function (EventInterface $event) use (&$merged, $fields, $staffId, $branchId): EventInterface {
                if ($merged || !$event instanceof StaffUpdated) {
                    return $event;
                }

                $merged = true;

                return new StaffUpdated(
                    staffId: $staffId,
                    branchId: $branchId,
                    changedFields: array_values(array_unique([...$event->changedFields, ...$fields])),
                );
            }
        );

        if (!$merged) {
            $this->recordThat(new StaffUpdated(
                staffId: $staffId,
                branchId: $branchId,
                changedFields: $fields,
            ));
        }
    }

    /**
     * @throws InvalidValueException
     */
    private static function normaliseName(string $fullName): string
    {
        $trimmed = trim(preg_replace('/\s+/u', ' ', $fullName) ?? '');

        if ('' === $trimmed) {
            throw InvalidValueException::because('Staff name', 'must not be empty');
        }

        return mb_substr($trimmed, 0, self::MAX_NAME_LENGTH);
    }

    /**
     * Trims a role, capping its length and treating blank as "none".
     */
    private static function normaliseRole(?string $role): ?string
    {
        if (null === $role) {
            return null;
        }

        $trimmed = trim(preg_replace('/\s+/u', ' ', $role) ?? '');

        if ('' === $trimmed) {
            return null;
        }

        return mb_substr($trimmed, 0, self::MAX_ROLE_LENGTH);
    }

    /**
     * @throws InvalidValueException When the commission is outside 0..100.
     */
    private static function validateCommission(int $commissionPct): int
    {
        if ($commissionPct < 0 || $commissionPct > self::MAX_COMMISSION) {
            throw InvalidValueException::because(
                'Staff commission',
                sprintf('must be a percentage between 0 and %d', self::MAX_COMMISSION),
                (string) $commissionPct
            );
        }

        return $commissionPct;
    }

    /**
     * @throws InvalidValueException
     */
    private static function validateDisplayOrder(int $displayOrder): int
    {
        if ($displayOrder < 0) {
            throw InvalidValueException::because(
                'Staff display order',
                'must not be negative',
                (string) $displayOrder
            );
        }

        return $displayOrder;
    }
}
