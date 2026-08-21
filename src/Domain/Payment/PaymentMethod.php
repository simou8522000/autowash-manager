<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Payment;

/**
 * How money was taken for a payment.
 *
 * A CLOSED SET, NOT A TOGGLE. Unlike the active/inactive enums elsewhere, this
 * names the tender used and never changes on a payment — a payment is an
 * immutable fact once recorded, so there is no transition here, only a fixed
 * vocabulary the reporting layer groups by.
 *
 * The four cases are the tenders a car wash actually handles at the counter and
 * online. A processor name (which card network, which wallet) is detail for the
 * `reference` field, not a new case here: the money screen groups by tender, and
 * splitting "card" into a dozen networks would fracture that total for no
 * operational gain.
 */
enum PaymentMethod: string
{
    case Cash         = 'cash';
    case Card         = 'card';
    case BankTransfer = 'bank_transfer';
    case Online       = 'online';
}
