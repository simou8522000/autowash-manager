<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\WashBay\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A wash bay has been added to a branch.
 *
 * Identifiers only, matching every other creation event in the system: this
 * payload is mirrored to a public WordPress action and the audit trail (§14.8),
 * and a listener needing the label loads the record by id. Keeping the shape
 * uniform also means the label can be renamed later without the event ever having
 * carried a stale copy of it.
 *
 * Recorded at create() time with a zero id; the repository rewrites it with the
 * real id in assignId() once the row exists.
 */
final class WashBayCreated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $washBayId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'wash_bay_created';
    }

    public function payload(): array
    {
        return [
            'wash_bay_id' => $this->washBayId,
            'branch_id'   => $this->branchId,
        ];
    }
}
