<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch;

/**
 * Permits every currency change.
 *
 * Correct for Phase 2 and no longer: no bookings, payments or invoices exist,
 * so no branch can have financial history.
 *
 * THIS CLASS MUST BE REPLACED when the booking domain lands. It is registered
 * in the container against CurrencyChangeGuardInterface, so replacing it is a
 * one-line binding change and no call site moves.
 *
 * Named for what it asserts rather than "AlwaysAllow", so that a developer who
 * finds it still bound after bookings exist can see immediately that the
 * assertion is no longer true.
 *
 * @see CurrencyChangeGuardInterface
 */
final class NoFinancialRecordsGuard implements CurrencyChangeGuardInterface
{
    public function allowsCurrencyChange(BranchId $branchId): bool
    {
        return true;
    }
}
