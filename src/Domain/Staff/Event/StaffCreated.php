<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Staff\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A staff member has been added to a branch's roster.
 *
 * Identifiers only. The name and phone number are personal data, and this
 * payload is mirrored to a public WordPress action and the audit trail (§14.8) —
 * a listener needing them loads the record by id.
 *
 * Recorded at create() time with a zero id; the repository rewrites it with the
 * real id in assignId() once the row exists.
 */
final class StaffCreated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $staffId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'staff_created';
    }

    public function payload(): array
    {
        return [
            'staff_id'  => $this->staffId,
            'branch_id' => $this->branchId,
        ];
    }
}
