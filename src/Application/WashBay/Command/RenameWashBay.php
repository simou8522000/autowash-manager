<?php

declare(strict_types=1);

namespace AutoWashManager\Application\WashBay\Command;

use AutoWashManager\Domain\WashBay\WashBayId;

/**
 * The intent to relabel a wash bay.
 *
 * NAMED FOR WHAT IT DOES, not UpdateWashBayDetails. Service and Staff use the
 * "details" name because each carries several fields; a bay has exactly one
 * editable detail, and a command called "details" holding a single value would
 * describe itself less accurately than the operation it wraps. If a bay ever
 * gains a second editable field the pair should be reconsidered together.
 *
 * Display order is deliberately absent — it is set positionally by
 * ReorderWashBays, so ordering is expressed once, as a whole sequence, rather
 * than as individual numbers a caller has to keep consistent. This mirrors
 * UpdateStaffDetails.
 */
final readonly class RenameWashBay
{
    public function __construct(
        public WashBayId $washBayId,
        public string $name,
    ) {
    }
}
