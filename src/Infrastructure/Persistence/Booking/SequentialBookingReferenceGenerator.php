<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Booking;

use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingReferenceGeneratorInterface;
use AutoWashManager\Domain\Booking\BookingRepositoryInterface;
use AutoWashManager\Domain\Booking\Exception\BookingPersistenceException;
use AutoWashManager\Domain\Branch\BranchId;

/**
 * Produces per-branch sequential booking references: BK-000001, BK-000002, ...
 *
 * WHY THIS LIVES IN INFRASTRUCTURE. Generating a reference is a domain need, but
 * generating a UNIQUE one requires knowing which references are already taken —
 * knowledge that lives in the database. The Domain declares the contract
 * (BookingReferenceGeneratorInterface); this class satisfies it, and is the only
 * place in the codebase that decides what a reference looks like.
 *
 * WHY SEQUENTIAL. An operator reads this number down a phone line and types it
 * into a search box. "BK-000042" survives that trip in a way a random token does
 * not. The accepted cost is that the number leaks a rough booking volume for the
 * branch — acceptable for an internal operations reference that is never a
 * security boundary. (Nothing may ever authenticate on a reference; it is a
 * lookup key, not a secret.)
 *
 * HOW UNIQUENESS IS REACHED. The candidate starts from the branch's booking count
 * plus one, then probes with the repository's cheap referenceExists() — a
 * SELECT 1, never an aggregate hydration — walking forward until a free number is
 * found. Counting rather than reading MAX() keeps the generator inside the
 * approved repository contract.
 *
 * The count can under-shoot after rows are removed or when two requests race, so
 * a probe loop rather than a bare count is what actually guarantees uniqueness.
 * The database's UNIQUE (branch_id, reference) index remains the final backstop:
 * if two requests somehow settle on the same number, the second INSERT fails
 * loudly rather than silently duplicating.
 */
final class SequentialBookingReferenceGenerator implements BookingReferenceGeneratorInterface
{
    /**
     * Kept short: this is typed and spoken constantly.
     */
    private const PREFIX = 'BK-';

    /**
     * Zero-padding width. Numbers beyond this simply grow — padding is cosmetic,
     * never a limit.
     */
    private const PAD_LENGTH = 6;

    /**
     * Probes before giving up. Reaching this means fifty consecutive numbers are
     * taken, which indicates a genuine fault rather than ordinary contention.
     */
    private const MAX_ATTEMPTS = 50;

    public function __construct(
        private readonly BookingRepositoryInterface $bookings,
    ) {
    }

    /**
     * @throws BookingPersistenceException When no free reference is found.
     */
    public function generate(BranchId $branchId): BookingReference
    {
        $next = $this->bookings->countAll($branchId) + 1;

        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; ++$attempt) {
            $candidate = $this->format($next + $attempt);

            if (!$this->bookings->referenceExists($branchId, $candidate)) {
                return $candidate;
            }
        }

        throw BookingPersistenceException::writeFailed('reference generation');
    }

    private function format(int $number): BookingReference
    {
        return BookingReference::fromString(
            self::PREFIX . str_pad((string) $number, self::PAD_LENGTH, '0', STR_PAD_LEFT)
        );
    }
}
