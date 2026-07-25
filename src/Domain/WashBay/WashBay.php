<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\WashBay;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Aggregate\AggregateRoot;
use AutoWashManager\Domain\Shared\Aggregate\HasTimestamps;
use AutoWashManager\Domain\Shared\Aggregate\RecordsDomainEvents;
use AutoWashManager\Domain\Shared\ComparableName;
use AutoWashManager\Domain\Shared\Event\EventInterface;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\WashBay\Event\WashBayActivated;
use AutoWashManager\Domain\WashBay\Event\WashBayCreated;
use AutoWashManager\Domain\WashBay\Event\WashBayDeactivated;
use AutoWashManager\Domain\WashBay\Event\WashBayUpdated;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A physical washing position at a branch: Bay 1, the tunnel, the detailing pit.
 * Aggregate root.
 *
 * WHAT IT IS FOR. A bay is the unit of a branch's CAPACITY. It exists so that a
 * later scheduling module can answer "how many cars can this branch have in hand
 * at once, and where does this booking go?". Everything in this aggregate serves
 * that one question; nothing else is admitted.
 *
 * DELIBERATELY AS SMALL AS Staff. It names a place and says whether that place
 * counts towards capacity. Opening hours, maintenance windows, equipment,
 * vehicle-size limits, which services a bay can perform, which staff work it, and
 * the bookings currently in it are all real needs and all belong to later
 * modules. Each of them would be cheap to add here today and expensive to unpick
 * later, because each drags a lifecycle of its own into an aggregate whose entire
 * lifecycle is one flag.
 *
 * NO SCHEDULING STATE. There is no isOccupied(), no currentBooking, no
 * occupy()/release(). Occupancy is a fact about a moment in time, derived from
 * bookings; storing it on the bay would create a second source of truth that goes
 * wrong the first time a booking is moved, cancelled, or written by two requests
 * at once. The Calendar/Scheduling module derives it from the booking table.
 *
 * NO CAPACITY NUMBER. A bay holds one vehicle; a place that holds three is three
 * bays. Keeping the unit indivisible means the scheduler can count rows instead
 * of summing a field it would have to trust.
 *
 * IDENTITY. WashBayId is the only identity. The label is a business marker — it
 * is editable, and it may be reused once an old bay is retired — so it could
 * never be the key. Because the id is stable, relabelling a bay never orphans
 * whatever comes to reference it.
 *
 * BRANCH IS IMMUTABLE. A bay is a fixed physical structure; it belongs to one
 * branch for life and there is no method to move it. A bay at another branch is a
 * different bay.
 *
 * NAMES ARE UNIQUE AMONG ACTIVE BAYS. Unlike Staff — where two people called John
 * Smith is ordinary — two active bays labelled "Bay 2" is a data-entry mistake
 * every time: staff pick a bay by its label, and two identical labels make the
 * choice meaningless. The rule is enforced in the application layer via
 * activeNameExists(), the same seam Service and Vehicle use, because the
 * aggregate cannot see its siblings.
 *
 * NO STATE MACHINE. activate() and deactivate() are an idempotent toggle with no
 * ordered progression, so unlike Booking there is no transition table and no
 * transition exception. A decommissioned bay is deactivated, never deleted
 * (ADR-018).
 *
 * Events are recorded, not dispatched; the repository releases them only after a
 * successful commit (ADR-010).
 */
final class WashBay implements AggregateRoot
{
    use RecordsDomainEvents;
    use HasTimestamps;

    /**
     * A bay label is a short physical marker — "Bay 3", "Tunnel", "مغسلة ١" —
     * not prose, so it is capped well below the 150 that Service and Staff names
     * allow. Anything longer is a description, and descriptions are not part of
     * this aggregate.
     */
    private const MAX_NAME_LENGTH = 100;

    private function __construct(
        private ?WashBayId $id,
        private readonly BranchId $branchId,
        private string $name,
        private WashBayStatus $status,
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
     * Adds a bay to a branch. Records WashBayCreated.
     *
     * That no other ACTIVE bay at the branch already holds this name is a
     * cross-aggregate rule the application layer checks, since the aggregate
     * cannot load its siblings.
     *
     * @throws InvalidValueException When the name is empty or the display order
     *                               is negative.
     */
    public static function create(
        BranchId $branchId,
        string $name,
        int $displayOrder = 0,
        ?DateTimeImmutable $now = null,
    ): self {
        $timestamp = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));

        $washBay = new self(
            id: null,
            branchId: $branchId,
            name: self::normaliseName($name),
            status: WashBayStatus::Active,
            displayOrder: self::validateDisplayOrder($displayOrder),
            createdAt: $timestamp,
            updatedAt: $timestamp,
        );

        $washBay->recordThat(new WashBayCreated(
            washBayId: 0,
            branchId: $branchId->toInt(),
        ));

        return $washBay;
    }

    /**
     * Rebuilds a bay from storage. Records no events.
     *
     * @internal Repository mapper only.
     */
    public static function reconstitute(
        WashBayId $id,
        BranchId $branchId,
        string $name,
        WashBayStatus $status,
        int $displayOrder,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            branchId: $branchId,
            name: $name,
            status: $status,
            displayOrder: $displayOrder,
            createdAt: self::toUtc($createdAt),
            updatedAt: self::toUtc($updatedAt),
        );
    }

    // -----------------------------------------------------------------------
    // Identity
    // -----------------------------------------------------------------------

    public function id(): ?WashBayId
    {
        return $this->id;
    }

    /**
     * @throws InvalidValueException When not yet persisted.
     */
    public function requireId(): WashBayId
    {
        if (null === $this->id) {
            throw InvalidValueException::because('Wash bay', 'has not been persisted yet and has no identifier');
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
    public function assignId(WashBayId $id): void
    {
        if (null !== $this->id) {
            throw InvalidValueException::because('Wash bay', 'already has an identifier and cannot be reassigned');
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
     * The form the duplicate-label rule matches on.
     *
     * Derived rather than stored, so it can never drift from the label it
     * describes. The repository persists it into an indexed column purely so the
     * check does not scan the branch's bays on a write path.
     */
    public function comparableName(): string
    {
        return ComparableName::from($this->name)->value();
    }

    public function status(): WashBayStatus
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
     * Returns the bay to the branch's capacity. Idempotent.
     */
    public function activate(?DateTimeImmutable $now = null): void
    {
        if ($this->status->isActive()) {
            return;
        }

        $this->status = WashBayStatus::Active;
        $this->touch($now);

        $this->recordThat(new WashBayActivated(
            washBayId: $this->id?->toInt() ?? 0,
            branchId: $this->branchId->toInt(),
        ));
    }

    /**
     * Takes the bay out of the branch's capacity. Idempotent. This is the only
     * removal there is.
     */
    public function deactivate(?DateTimeImmutable $now = null): void
    {
        if (!$this->status->isActive()) {
            return;
        }

        $this->status = WashBayStatus::Inactive;
        $this->touch($now);

        $this->recordThat(new WashBayDeactivated(
            washBayId: $this->id?->toInt() ?? 0,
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

        $washBayId = $this->id?->toInt() ?? 0;
        $branchId  = $this->branchId->toInt();

        $merged = false;
        $this->mapRecordedEvents(
            static function (EventInterface $event) use (&$merged, $fields, $washBayId, $branchId): EventInterface {
                if ($merged || !$event instanceof WashBayUpdated) {
                    return $event;
                }

                $merged = true;

                return new WashBayUpdated(
                    washBayId: $washBayId,
                    branchId: $branchId,
                    changedFields: array_values(array_unique([...$event->changedFields, ...$fields])),
                );
            }
        );

        if (!$merged) {
            $this->recordThat(new WashBayUpdated(
                washBayId: $washBayId,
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
            throw InvalidValueException::because('Wash bay name', 'must not be empty');
        }

        return mb_substr($trimmed, 0, self::MAX_NAME_LENGTH);
    }

    /**
     * @throws InvalidValueException
     */
    private static function validateDisplayOrder(int $displayOrder): int
    {
        if ($displayOrder < 0) {
            throw InvalidValueException::because(
                'Wash bay display order',
                'must not be negative',
                (string) $displayOrder
            );
        }

        return $displayOrder;
    }
}
