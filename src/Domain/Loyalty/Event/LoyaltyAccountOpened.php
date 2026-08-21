<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Loyalty\Event;

use AutoWashManager\Domain\Shared\Event\AbstractDomainEvent;

/**
 * A loyalty account has been opened for a customer at a branch.
 *
 * Identifiers only, matching every other creation event. Recorded at open() with
 * a zero id; the repository rewrites it in assignId() once the row exists.
 */
final class LoyaltyAccountOpened extends AbstractDomainEvent
{
    public function __construct(
        public readonly int $loyaltyAccountId,
        public readonly int $branchId,
        public readonly int $customerId,
    ) {
        parent::__construct();
    }

    public function name(): string
    {
        return 'loyalty_account_opened';
    }

    public function payload(): array
    {
        return [
            'loyalty_account_id' => $this->loyaltyAccountId,
            'branch_id'          => $this->branchId,
            'customer_id'        => $this->customerId,
        ];
    }
}
