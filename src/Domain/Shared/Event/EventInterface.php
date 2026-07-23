<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Shared\Event;

use DateTimeImmutable;

/**
 * Contract for a domain event.
 *
 * Domain events record that something business-meaningful has already happened.
 * They are immutable and named in the past tense — BranchDeactivated, never
 * DeactivateBranch. An event is a statement of fact, not an instruction.
 *
 * Events exist so that a service does not accumulate a new responsibility on
 * every release. Without them, each feature adds a line to a method that should
 * be stable: send confirmation, award loyalty points, notify staff, write an
 * audit entry. With them, the service emits the event and finishes; every
 * downstream concern is a listener added without touching the service (ADR-010).
 *
 * WHY THIS CONTRACT LIVES IN DOMAIN. A domain event is a domain concept, so the
 * Domain must be able to define and emit one without depending on any outer
 * layer. The dispatch *mechanism* is plumbing and lives in Core; the event
 * *contract* is part of the model and lives here. Core's dispatcher depends
 * inward on this interface — the correct direction — rather than the Domain
 * depending outward on Core (ADR-017).
 */
interface EventInterface
{
    /**
     * Stable machine name, used for the mirrored WordPress action.
     *
     * Convention: snake_case without the plugin prefix — the dispatcher adds it.
     * For example 'branch_created' becomes the action 'awm_branch_created'.
     */
    public function name(): string;

    /**
     * When the event occurred. Always UTC (ARCHITECTURE.md §10.5).
     */
    public function occurredAt(): DateTimeImmutable;

    /**
     * Scalar representation of the event payload.
     *
     * Used for the mirrored WordPress action and for the audit trail. Must
     * contain no objects, so that third-party listeners and the event log are
     * never coupled to our internal object graph.
     *
     * @return array<string, scalar|array<array-key, scalar|null>|null>
     */
    public function payload(): array;
}
