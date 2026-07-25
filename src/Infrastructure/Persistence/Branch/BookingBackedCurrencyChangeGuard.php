<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Branch;

use AutoWashManager\Domain\Booking\BookingRepositoryInterface;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\CurrencyChangeGuardInterface;

/**
 * Refuses a branch currency change once that branch has taken any booking.
 *
 * This is the real implementation CurrencyChangeGuardInterface was written for.
 * Its predecessor, NoFinancialRecordsGuard, permitted every change on the stated
 * premise that no financial tables existed — a premise that stopped being true
 * the moment the Booking module shipped.
 *
 * WHAT IT PROTECTS. `awm_bookings.total_minor_units` and
 * `awm_booking_items.unit_price_minor` are bare integers. Their meaning comes
 * entirely from the currency recorded beside them, which is the branch's. Switch
 * a branch from SAR to USD while bookings exist and every historical amount is
 * silently reinterpreted: a 15000 that meant 150.00 SAR starts reading as
 * $150.00. Nothing throws. The revenue reports simply become fiction, and the
 * operator has no way to notice until the books stop reconciling.
 *
 * WHY EVERY BOOKING COUNTS, NOT JUST COMPLETED ONES. countAll() is deliberate
 * rather than a status-filtered count. A cancelled or no-show booking still holds
 * stored minor units and still appears in historical reporting, so it is just as
 * corruptible as a completed one. The conservative reading is the correct one:
 * the question is "does stored money exist for this branch?", not "was it
 * earned?".
 *
 * WHY IT LIVES IN INFRASTRUCTURE. The interface docblock names this exactly:
 * answering the question requires querying bookings, which the Domain must not
 * reach into, so the interface is the seam and the implementation sits outside.
 * It is placed alongside the other Branch persistence adapters because it is a
 * Branch contract, even though the data it consults belongs to Booking.
 *
 * It reads through BookingRepositoryInterface and never touches wpdb, so it stays
 * behind the same abstraction as every other consumer of booking data and gains
 * the repository's branch scoping for free.
 */
final class BookingBackedCurrencyChangeGuard implements CurrencyChangeGuardInterface
{
    public function __construct(
        private readonly BookingRepositoryInterface $bookings,
    ) {
    }

    public function allowsCurrencyChange(BranchId $branchId): bool
    {
        return 0 === $this->bookings->countAll($branchId);
    }
}
