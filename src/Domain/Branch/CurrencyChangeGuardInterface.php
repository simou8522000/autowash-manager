<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch;

/**
 * Decides whether a branch's currency may still be changed.
 *
 * A branch's currency must become immutable the moment money has moved through
 * it. Changing SAR to USD on a branch holding 2,000 historical bookings would
 * silently reinterpret every stored minor-unit amount: a 15000 that meant
 * 150.00 SAR would start reading as $150.00. Nothing would error. The revenue
 * reports would simply become fiction.
 *
 * WHY AN INTERFACE RATHER THAN A BOOLEAN PARAMETER.
 *
 * `changeCurrency(Currency $new, bool $hasTransactions)` would work, but it puts
 * the burden of asking the right question on every caller, and a caller that
 * forgets — or passes `false` because it is convenient — defeats the rule
 * silently. Making it a collaborator means the entity states the requirement
 * ("prove this is safe") and cannot be satisfied by an absent-minded literal.
 *
 * It also keeps the Domain honest about a dependency it genuinely has:
 * answering the question requires querying bookings and payments, which live in
 * layers the Domain must not reach into. The interface is the seam.
 *
 * Phase 2 ships NoFinancialRecordsGuard, which always permits the change
 * because no financial tables exist yet. When bookings arrive, an
 * infrastructure-backed implementation replaces it in the container and every
 * call site is protected without modification.
 */
interface CurrencyChangeGuardInterface
{
    /**
     * Whether the branch has no financial history and may still change currency.
     */
    public function allowsCurrencyChange(BranchId $branchId): bool;
}
