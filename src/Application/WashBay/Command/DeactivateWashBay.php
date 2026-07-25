<?php

declare(strict_types=1);

namespace AutoWashManager\Application\WashBay\Command;

use AutoWashManager\Domain\WashBay\WashBayId;

/**
 * The intent to take a bay out of the branch's capacity.
 *
 * This is the only removal there is (ADR-018): the record and the history
 * pointing at it survive.
 *
 * The command says nothing about why, and nothing about for how long. A bay shut
 * for a fortnight's resurfacing is an availability window and belongs to a later
 * module; this command means the bay has left the branch's capacity for the
 * foreseeable future.
 */
final readonly class DeactivateWashBay
{
    public function __construct(
        public WashBayId $washBayId,
    ) {
    }
}
