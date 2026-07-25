<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Staff\Command;

use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Staff\StaffId;

/**
 * The intent to correct a staff member's details.
 *
 * Display order is deliberately absent — it is set positionally by
 * ReorderStaff, so that ordering is expressed once, as a whole sequence, rather
 * than as individual numbers a caller has to keep consistent.
 *
 * A null phone means "no number held", and clearing an existing one is a real
 * change the aggregate records.
 */
final readonly class UpdateStaffDetails
{
    public function __construct(
        public StaffId $staffId,
        public string $fullName,
        public ?PhoneNumber $phone = null,
    ) {
    }
}
