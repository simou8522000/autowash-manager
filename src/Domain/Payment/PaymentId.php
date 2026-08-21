<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Payment;

use AutoWashManager\Domain\Shared\AbstractId;

/**
 * Identifier for a payment.
 *
 * Surrogate identity. A payment may carry an external reference (a card
 * processor's transaction id), but that is supplied by another system, is not
 * guaranteed present or unique here, and is never the key. The numeric key is
 * what invoices and reconciliation reference.
 */
final readonly class PaymentId extends AbstractId
{
    protected static function label(): string
    {
        return 'Payment ID';
    }
}
