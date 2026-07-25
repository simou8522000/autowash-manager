<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch;

/**
 * Permits every currency change.
 *
 * NO LONGER BOUND IN THE CONTAINER, AND MUST NOT BE. Its premise — that no
 * bookings, payments or invoices exist, so no branch can have financial history
 * — expired when the Booking module shipped. The container now binds
 * BookingBackedCurrencyChangeGuard against CurrencyChangeGuardInterface, which
 * refuses the change once a branch has taken any booking.
 *
 * Retained solely as a permissive stub for domain unit tests, which exercise
 * Branch::changeCurrency() in isolation and need a guard that says yes without
 * dragging a repository into a pure Domain test.
 *
 * Named for what it asserts rather than "AlwaysAllow", so that a developer who
 * ever finds it bound in production can see immediately that the assertion is
 * no longer true.
 *
 * @see CurrencyChangeGuardInterface
 * @see \AutoWashManager\Infrastructure\Persistence\Branch\BookingBackedCurrencyChangeGuard
 */
final class NoFinancialRecordsGuard implements CurrencyChangeGuardInterface
{
    public function allowsCurrencyChange(BranchId $branchId): bool
    {
        return true;
    }
}
