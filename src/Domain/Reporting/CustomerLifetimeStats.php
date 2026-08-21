<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Reporting;

use AutoWashManager\Domain\Shared\Money;
use DateTimeImmutable;

/**
 * A customer's lifetime figures, derived from their completed bookings.
 *
 * Unlike CustomerRevenue (a period-bounded top-N row), this is the running
 * total a CRM shows on a customer's card: how many times they have visited, how
 * much they have spent in all, and when they were last here. Computed in SQL by
 * the reporting layer, never by counting in PHP.
 */
final readonly class CustomerLifetimeStats
{
    public function __construct(
        public int $customerId,
        public int $visits,
        public Money $spent,
        public ?DateTimeImmutable $lastVisitAt,
    ) {
    }
}
