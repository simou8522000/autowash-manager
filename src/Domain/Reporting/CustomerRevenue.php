<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Reporting;

use AutoWashManager\Domain\Shared\Money;

/**
 * One customer's completed-booking count and value over a range — the row behind
 * a top-customers or lifetime-value report.
 *
 * It carries only the customer's id, not their name: a name lives on the
 * customers table, and joining it into this aggregation would couple two tables
 * for a label. Resolving the bounded set of ids to names is a Presentation
 * concern, done with a single batched read — never a per-row lookup.
 *
 * `bookings` is the count of Completed bookings; `revenue` is their total value in
 * the branch's currency.
 */
final readonly class CustomerRevenue
{
    public function __construct(
        public int $customerId,
        public int $bookings,
        public Money $revenue,
    ) {
    }
}
