<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking;

use AutoWashManager\Domain\Branch\BranchId;

/**
 * Produces a unique BookingReference for a new booking at a branch.
 *
 * WHY THIS IS A DOMAIN CONTRACT WITH AN INFRASTRUCTURE IMPLEMENTATION. Generating
 * a reference is a domain need — every booking must have one — but doing it
 * *uniquely* requires knowledge the domain does not have: the references already
 * taken, which lives in the database. Rather than let the application service own
 * a generation algorithm (which would put a business rule in an orchestrator) or
 * let the aggregate reach for persistence (which it must never do), the contract
 * is declared here in Domain and satisfied in Infrastructure.
 *
 * The implementation decides the format (sequential vs. random, prefix, padding)
 * and guarantees uniqueness — typically by checking the repository's cheap
 * existence method and retrying on the rare collision. BookingService only
 * orchestrates: it asks for a reference and hands it to Booking::schedule().
 *
 * The branch is a parameter because references are scoped and numbered per
 * branch, matching the branch-scoping applied everywhere else (ADR-008).
 */
interface BookingReferenceGeneratorInterface
{
    public function generate(BranchId $branchId): BookingReference;
}
