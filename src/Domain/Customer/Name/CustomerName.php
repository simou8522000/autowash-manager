<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Customer\Name;

use AutoWashManager\Domain\Customer\CustomerType;

/**
 * A customer's name, abstracted over the individual and business cases.
 *
 * This interface exists to avoid forcing a company into a person-shaped model.
 * A `first name / last name` structure is wrong for "Al-Salam Logistics", and
 * bolting a nullable company field onto a person name is the kind of compromise
 * that becomes a painful refactor the moment invoicing, VAT and legal entities
 * arrive. Instead each case is its own value object — PersonName, BusinessName —
 * and this contract is what the rest of the domain depends on.
 *
 * The concrete implementation is chosen by CustomerType, and each name reports
 * its own type, so the two can never disagree.
 *
 * displayName() is the single rendering every consumer can rely on regardless of
 * type: it is what appears on a screen, a receipt, or in a search result, and it
 * is what the persistence layer denormalises into an indexed column so that
 * customers can be listed and searched uniformly.
 *
 * @see PersonName
 * @see BusinessName
 */
interface CustomerName
{
    /**
     * A single human-readable name, valid for any customer type.
     */
    public function displayName(): string;

    /**
     * The customer type this name represents.
     */
    public function type(): CustomerType;

    /**
     * Value equality, including type: a PersonName and a BusinessName are never
     * equal even if their display names coincide.
     */
    public function equals(CustomerName $other): bool;
}
