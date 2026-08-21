<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Payment;

use AutoWashManager\Domain\Shared\Money;

/**
 * A branch's takings over a period: the grand total and the split by tender.
 *
 * Single-currency by construction — it is built from one branch's payments, and
 * a branch has one currency — so every Money here shares it and the total is a
 * meaningful sum.
 */
final readonly class PaymentsSummary
{
    /**
     * @param array<string, Money> $byMethod Keyed by PaymentMethod value.
     */
    public function __construct(
        public Money $total,
        public array $byMethod,
    ) {
    }
}
