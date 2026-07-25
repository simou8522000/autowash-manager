<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\ServiceCatalog\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A new catalogue service has been added to a branch.
 *
 * Identifiers only. The name and price are business data a third-party listener
 * has no automatic right to, and this payload is mirrored to a public WordPress
 * action (§14.8); a listener that needs them loads the service by id.
 *
 * Recorded at create() time with a zero id; the repository rewrites it with the
 * real id in assignId() once the row exists.
 */
final class ServiceCreated extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $serviceId,
        public readonly int $branchId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'service_created';
    }

    public function payload(): array
    {
        return [
            'service_id' => $this->serviceId,
            'branch_id'  => $this->branchId,
        ];
    }
}
